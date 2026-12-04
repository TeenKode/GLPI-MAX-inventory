<?php

use GlpiPlugin\Maxinventory\Dialog;
use GlpiPlugin\Maxinventory\Inventory;
use GlpiPlugin\Maxinventory\Max;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

umask(0077);
try {
    $configPath = $argv[1] ?? '/etc/glpi-max-inventory/config.json';
    $contents = @file_get_contents($configPath);
    if ($contents === false) {
        throw new RuntimeException('Cannot read configuration');
    }
    $config = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
    if (empty($config['token']) || preg_match('/[\x00-\x20\x7f]/', $config['token'])
        || !is_readable($config['ca_bundle'] ?? '') || !is_dir($config['state_directory'] ?? '')
        || !is_readable(($config['glpi_root'] ?? '') . '/vendor/autoload.php')
        || !is_array($config['accounts'] ?? null)
    ) {
        throw new RuntimeException('Check token, CA bundle, state directory, GLPI root and accounts');
    }
    foreach ($config['accounts'] as $maxUser => $account) {
        if (!preg_match('/\A[1-9]\d{0,18}\z/', (string) $maxUser)
            || !is_int($account['glpi_user'] ?? null) || $account['glpi_user'] <= 0
            || !is_int($account['profile'] ?? null) || $account['profile'] <= 0
            || !is_int($account['entity'] ?? null) || $account['entity'] < 0
        ) {
            throw new RuntimeException('Invalid MAX to GLPI account mapping');
        }
    }
    foreach (['curl', 'mbstring'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('Missing PHP extension: ' . $extension);
        }
    }
    foreach (['/usr/bin/zbarimg', '/usr/bin/tesseract', '/usr/bin/timeout'] as $program) {
        if (!is_executable($program)) {
            throw new RuntimeException('Missing executable: ' . $program);
        }
    }
    $directory = rtrim($config['state_directory'], '/');
    $lock = fopen("$directory/worker.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Cannot acquire the worker lock');
    }
    $statePath = "$directory/state.json";
    $state = is_file($statePath)
        ? json_decode(file_get_contents($statePath), true, 64, JSON_THROW_ON_ERROR)
        : ['marker' => null, 'runs' => [], 'seen' => []];

    chdir($config['glpi_root']);
    require $config['glpi_root'] . '/vendor/autoload.php';
    $kernel = new \Glpi\Kernel\Kernel($config['glpi_env'] ?? null);
    $kernel->boot();
    if (!Plugin::isPluginActive('maxinventory') || !Plugin::isPluginActive('mobilescan')) {
        throw new RuntimeException('Activate MAX Inventory and Mobile Scan in GLPI');
    }
    if (!str_starts_with((string) (plugin_version_mobilescan()['version'] ?? ''), '0.6.0')) {
        throw new RuntimeException('MAX Inventory 0.1.0 requires Mobile Scan 0.6.0');
    }
    require_once Plugin::getPhpDir('mobilescan') . '/inc/service.php';
    foreach (['Max', 'Inventory', 'Labels', 'Dialog'] as $class) {
        require_once __DIR__ . '/../src/' . $class . '.php';
    }
    $max = new Max($config['token'], $config['ca_bundle']);
    $dialog = new Dialog($max, $directory);
    $me = (string) ($max->call('/me')['user_id'] ?? '');
    if ($me === '') {
        throw new RuntimeException('MAX did not return the bot ID');
    }
    if (!empty($state['bot']) && $state['bot'] !== $me) {
        throw new RuntimeException('State directory belongs to a different MAX bot');
    }
    $state['bot'] = $me;
    fwrite(STDOUT, "MAX Inventory 0.1.0 ready\n");
    if (in_array('--check', $argv, true)) {
        exit(0);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Startup: ' . get_class($error) . ': ' . $error->getMessage() . "\n");
    exit(1);
}

function saveMaxInventoryState(string $path, array $state): void
{
    $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $temporary = $path . '.tmp';
    if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
        throw new RuntimeException('Cannot persist polling state');
    }
}

$failures = 0;
while (true) {
    try {
        $query = ['timeout' => 25, 'limit' => 10, 'types' => 'message_created,bot_started'];
        if ($state['marker'] !== null) {
            $query['marker'] = $state['marker'];
        }
        $response = $max->call('/updates', $query);
        if (!is_array($response['updates'] ?? null)
            || ($response['updates'] && !is_int($response['marker'] ?? null))
        ) {
            throw new RuntimeException('MAX returned an invalid updates page');
        }
        foreach ($response['updates'] as $update) {
            $type = $update['update_type'] ?? '';
            if ($type === 'bot_started') {
                $sender = $update['user'] ?? [];
                $body = [
                    'mid' => 'start:' . ($sender['user_id'] ?? '') . ':' . ($update['timestamp'] ?? ''),
                    'text' => '/start',
                ];
            } else {
                $message = $update['message'] ?? [];
                if ($type !== 'message_created' || ($message['recipient']['chat_type'] ?? '') !== 'dialog') {
                    continue;
                }
                $sender = $message['sender'] ?? [];
                $body = $message['body'] ?? [];
            }
            $mid = $body['mid'] ?? '';
            $user = (string) ($sender['user_id'] ?? '');
            if (!preg_match('/\A[1-9]\d{0,18}\z/', $user) || !empty($sender['is_bot']) || $user === $me || $mid === '' || isset($state['seen'][$mid])) {
                continue;
            }
            if (!isset($config['accounts'][$user])) {
                if (($body['text'] ?? '') === '/start' || ($body['text'] ?? '') === '/id') {
                    $max->call('/messages', ['user_id' => $user], [
                        'text' => "Ваш ID в MAX: $user. Для доступа передайте его администратору GLPI.",
                    ]);
                }
                continue;
            }
            $account = $config['accounts'][$user];
            $accountKey = implode(':', [$user, $account['glpi_user'], $account['profile'], $account['entity']]);
            $run = $state['runs'][$accountKey] ?? [];
            try {
                $reply = ($body['text'] ?? '') === '/id'
                    ? "Ваш ID в MAX: $user."
                    : $dialog->handle($body, new Inventory($account), $run);
            } catch (DomainException $error) {
                $reply = $error->getMessage();
            } catch (PluginMobilescanError $error) {
                if ($error->status >= 500) {
                    throw $error;
                }
                $reply = $error->getMessage();
            }
            $max->call('/messages', ['user_id' => $user], ['text' => $reply]);
            $next = $state;
            $next['runs'][$accountKey] = $run;
            $next['seen'][$mid] = true;
            $next['seen'] = array_slice($next['seen'], -500, null, true);
            saveMaxInventoryState($statePath, $next);
            $state = $next;
        }
        $next = $state;
        $next['marker'] = $response['marker'] ?? $state['marker'];
        if ($next !== $state) {
            saveMaxInventoryState($statePath, $next);
            $state = $next;
        }
        $failures = 0;
    } catch (Throwable $error) {
        $failures++;
        $detail = str_starts_with($error->getMessage(), 'MAX HTTPS:') ? ' ' . $error->getMessage() : '';
        fwrite(STDERR, 'Polling retry: ' . get_class($error) . $detail . "\n");
        sleep(min(60, 2 ** min($failures, 6)));
        // Reboot GLPI periodically after failures, including a stale DB connection.
        if ($failures >= 5) {
            exit(1);
        }
    }
}
