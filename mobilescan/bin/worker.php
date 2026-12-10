<?php

use GlpiPlugin\Maxinventory\Dialog;
use GlpiPlugin\Maxinventory\Inventory;
use GlpiPlugin\Maxinventory\Max;
use GlpiPlugin\Maxinventory\Settings;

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
    if (!is_readable($config['ca_bundle'] ?? '') || !is_dir($config['state_directory'] ?? '')
        || !is_readable(($config['glpi_root'] ?? '') . '/vendor/autoload.php')
    ) {
        throw new RuntimeException('Check CA bundle, state directory and GLPI root');
    }
    foreach (['curl', 'mbstring', 'gd'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('Missing PHP extension: ' . $extension);
        }
    }
    foreach (['/usr/bin/zbarimg', '/usr/bin/tesseract', '/usr/bin/timeout'] as $program) {
        if (!is_executable($program)) {
            throw new RuntimeException('Missing executable: ' . $program);
        }
    }
    $languages=[];
    exec('/usr/bin/timeout -k 1 5 /usr/bin/tesseract --list-langs 2>/dev/null',$languages,$langStatus);
    if ($langStatus!==0 || !in_array('rus',$languages,true) || !in_array('eng',$languages,true)) {
        throw new RuntimeException('Missing Tesseract rus/eng language data');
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
    if (!Plugin::isPluginActive('mobilescan')) {
        throw new RuntimeException('Activate GLPI Inventory in GLPI');
    }
    if (!Plugin::isPluginActive('fields') || version_compare((string)(plugin_version_mobilescan()['version'] ?? '0'), '0.9.0', '<')) {
        throw new RuntimeException('GLPI Inventory 0.9.0 requires active Fields');
    }
    require_once Plugin::getPhpDir('mobilescan') . '/inc/service.php';
    foreach (['Max', 'Inventory', 'Labels', 'LabelEditor', 'Dialog', 'Settings'] as $class) {
        require_once __DIR__ . '/../src/' . $class . '.php';
    }
    $revision = Settings::revision();
    $settings = Settings::load($revision) ?? $config;
    if (empty($settings['token']) || ($settings['enabled'] ?? true) === false) {
        $message = empty($settings['token'])
            ? "Waiting for a MAX bot token in the GLPI plugin settings\n"
            : "MAX polling paused in the GLPI plugin settings\n";
        if (in_array('--check', $argv, true)) {
            fwrite(STDERR, $message);
            exit(1);
        }
        fwrite(STDOUT, $message);
        while (Settings::revision() === $revision) {
            sleep(5);
        }
        exit(0);
    }
    if (preg_match('/[\x00-\x20\x7f]/', $settings['token']) || !is_array($settings['accounts'] ?? null)) {
        throw new RuntimeException('Check MAX bot token and account mappings');
    }
    foreach ($settings['accounts'] as $maxUser => $account) {
        if (!preg_match('/\A[1-9]\d{0,18}\z/', (string) $maxUser)
            || !is_int($account['glpi_user'] ?? null) || $account['glpi_user'] <= 0
            || !is_int($account['profile'] ?? null) || $account['profile'] <= 0
            || !is_int($account['entity'] ?? null) || $account['entity'] < 0
            || (isset($account['recursive']) && !is_bool($account['recursive']))
        ) {
            throw new RuntimeException('Invalid MAX to GLPI account mapping');
        }
    }
    $max = new Max($settings['token'], $config['ca_bundle']);
    // Refuse to stage image data on persistent storage, including CLI runs.
    $scratch = realpath(getenv('RUNTIME_DIRECTORY') ?: '/run/glpi-max-inventory');
    if ($scratch===false || !is_dir($scratch) || !is_writable($scratch)) {
        throw new RuntimeException('Missing writable MAX runtime directory');
    }
    $fs=[];$exit=1;
    exec('/usr/bin/stat -f -c %T -- '.escapeshellarg($scratch),$fs,$exit);
    if ($exit!==0 || ($fs[0]??'')!=='tmpfs') {
        throw new RuntimeException('MAX photo runtime directory must be on tmpfs');
    }
    // The worker lock is held; remove only our tempnam files left by a crash.
    foreach (array_unique([$scratch,$directory]) as $tempDir) {
        foreach (glob($tempDir.'/{photo-,attachment-}*',GLOB_BRACE)?:[] as $file) {
            if (preg_match('/\\A(?:photo-|attachment-)[a-zA-Z0-9]{6}\\z/',basename($file)) && is_file($file) && !is_link($file)) {
                if (!unlink($file)) { throw new RuntimeException('Cannot clean stale MAX photo'); }
            }
        }
    }
    $dialog = new Dialog($max, $scratch, $settings['mobile_scan_url'] ?? $config['mobile_scan_url'] ?? '');
    $me = (string) ($max->call('/me')['user_id'] ?? '');
    if ($me === '') {
        throw new RuntimeException('MAX did not return the bot ID');
    }
    if (!empty($state['bot']) && $state['bot'] !== $me) {
        throw new RuntimeException('State directory belongs to a different MAX bot');
    }
    $state['bot'] = $me;
    fwrite(STDOUT, "GLPI Inventory 0.9.0 MAX ready\n");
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
        if (Settings::revision() !== $revision) {
            exit(0);
        }
        $pruned=$state;
        foreach ($pruned['runs'] as &$storedRun) {
            \GlpiPlugin\Maxinventory\LabelEditor::expirePhotos($storedRun,time());
        }
        unset($storedRun);
        if ($pruned!==$state) { saveMaxInventoryState($statePath,$pruned); $state=$pruned; }
        $query = ['timeout' => 25, 'limit' => 10, 'types' => 'message_created,bot_started,message_callback'];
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
            $callbackId = null;
            if ($type === 'bot_started') {
                $sender = $update['user'] ?? [];
                $body = [
                    'mid' => 'start:' . ($sender['user_id'] ?? '') . ':' . ($update['timestamp'] ?? ''),
                    'text' => '/start',
                ];
            } elseif ($type === 'message_callback') {
                $callback = $update['callback'] ?? [];
                $callbackId = $callback['callback_id'] ?? null;
                $payload = $callback['payload'] ?? null;
                if (($update['message']['recipient']['chat_type'] ?? '') !== 'dialog'
                    || !is_string($callbackId) || $callbackId === ''
                    || !is_string($payload) || !str_starts_with($payload, '/')
                ) {
                    continue;
                }
                $sender = $callback['user'] ?? [];
                $body = ['mid' => 'callback:' . $callbackId, 'text' => $payload];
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
            if (!isset($settings['accounts'][$user])) {
                if (($body['text'] ?? '') === '/start' || ($body['text'] ?? '') === '/id') {
                    $max->call('/messages', ['user_id' => $user], [
                        'text' => "Ваш ID в MAX: $user. Для доступа передайте его администратору GLPI.",
                    ]);
                } elseif ($callbackId !== null) {
                    $max->call('/answers', ['callback_id' => $callbackId], ['notification' => 'Доступ к GLPI не настроен.']);
                }
                continue;
            }
            $account = $settings['accounts'][$user];
            $accountKey = implode(':', [$user, $account['glpi_user'], $account['profile'], $account['entity']]);
            $run = $state['runs'][$accountKey] ?? [];
            $progress = null;
            $workingWithPhoto = ($settings['photo_progress'] ?? true) && $callbackId === null && (!empty($run['uuid'])
                || in_array($run['mode'] ?? '', ['search','edit'], true) || in_array($run['editor']['input']['mode'] ?? '', ['read', 'photo', 'all'], true));
            if ($workingWithPhoto) {
                foreach ($body['attachments'] ?? [] as $attachment) {
                    if (($attachment['type'] ?? '') !== 'image') {
                        continue;
                    }
                    try {
                        $sent = $max->call('/messages', ['user_id' => $user], [
                            'text' => '⏳ Обрабатываю фото…', 'notify' => false,
                        ]);
                        $progress = $sent['message']['body']['mid'] ?? null;
                    } catch (RuntimeException | JsonException) {
                        // Continue recognition if MAX cannot show a progress message.
                    }
                    break;
                }
            }
            try {
                $reply = ($body['text'] ?? '') === '/id'
                    ? $dialog->menu("Ваш ID в MAX: $user.", $run)
                    : $dialog->handle($body, new Inventory($account, $settings['asset_types'] ?? null), $run);
            } catch (DomainException $error) {
                $reply = $dialog->menu($error->getMessage(), $run);
            } catch (PluginMobilescanError $error) {
                if ($error->status >= 500) {
                    throw $error;
                }
                $reply = $dialog->menu($error->getMessage(), $run);
            }
            try {
                if ($callbackId === null) {
                    if (is_string($progress) && $progress !== '') {
                        try {
                            $max->call('/messages', ['message_id' => $progress], $reply, 'PUT');
                        } catch (RuntimeException | JsonException) {
                            $max->call('/messages', ['user_id' => $user], $reply);
                        }
                    } else {
                        $max->call('/messages', ['user_id' => $user], $reply);
                    }
                } else {
                    $max->call('/answers', ['callback_id' => $callbackId], ['message' => $reply]);
                }
            } catch (RuntimeException $error) {
                $message = $error->getMessage();
                if (str_starts_with($message, 'MAX HTTPS: HTTP 400,') && str_contains($message, 'proto.payload')) {
                    fwrite(STDERR, "MAX rejected the keyboard; sent a plain-text reply instead.\n");
                    $max->call('/messages', ['user_id' => $user], [
                        'text' => $reply['text'] . "\nСписок команд: /help. Выбор кабинета: /rooms.",
                    ]);
                } elseif ($callbackId !== null && preg_match('/\AMAX HTTPS: HTTP (404|410),/', $message)) {
                    $max->call('/messages', ['user_id' => $user], $reply);
                } else {
                    throw $error;
                }
            }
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
