<?php

use GlpiPlugin\Maxinventory\Dialog;
use GlpiPlugin\Maxinventory\Inventory;
use GlpiPlugin\Maxinventory\Max;
use GlpiPlugin\Maxinventory\Settings;
use GlpiPlugin\Maxinventory\PhotoProgress;
use GlpiPlugin\Maxinventory\PhotoCancelled;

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
    if (!function_exists('proc_open')) { throw new RuntimeException('Missing proc_open for cancellable OCR'); }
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
    if (!Plugin::isPluginActive('fields') || version_compare((string)(plugin_version_mobilescan()['version'] ?? '0'), '0.9.6', '<')) {
        throw new RuntimeException('GLPI Inventory 0.9.6 requires active Fields');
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
    fwrite(STDOUT, "GLPI Inventory 0.9.6 MAX ready\n");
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

// Persist the entire fetched page before acknowledging its marker to MAX.
// New messages arriving during OCR enter the same queue, in arrival order.
function pollInventoryUpdates(Max $max,array &$state,string $statePath,int $timeout): void
{
    $query=['timeout'=>$timeout,'limit'=>10,'types'=>'message_created,bot_started,message_callback'];
    if($state['marker']!==null){$query['marker']=$state['marker'];}
    $response=$max->call('/updates',$query,null,null,$timeout===0?3:40);
    if(!is_array($response['updates']??null)||($response['updates']&&!is_int($response['marker']??null))){
        throw new RuntimeException('MAX returned an invalid updates page');
    }
    $next=$state;
    $next['pending_updates']=array_merge($next['pending_updates']??[],$response['updates']);
    $next['marker']=$response['marker']??$state['marker'];
    if($next!==$state){saveMaxInventoryState($statePath,$next);$state=$next;}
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
        if(empty($state['pending_updates'])){pollInventoryUpdates($max,$state,$statePath,25);}
        while(!empty($state['pending_updates'])){
            $update=$state['pending_updates'][0];
            $keep=false;
            try {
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
            if(preg_match('/\A\/ocr-cancel [a-f0-9]{24}\z/',$body['text']??'')){
                if($callbackId!==null){$max->call('/answers',['callback_id'=>$callbackId],['notification'=>'Обработка уже завершена.']);}
                continue;
            }
            $account = $settings['accounts'][$user];
            $accountKey = implode(':', [$user, $account['glpi_user'], $account['profile'], $account['entity']]);
            $run = $state['runs'][$accountKey] ?? [];
            $progress = null;
            $cancelPayload='/ocr-cancel '.bin2hex(random_bytes(12));
            $workingWithPhoto = ($settings['photo_progress'] ?? true) && $callbackId === null && (!empty($run['uuid'])
                || in_array($run['mode'] ?? '', ['search','edit'], true) || in_array($run['editor']['input']['mode'] ?? '', ['read', 'photo', 'all'], true));
            if ($workingWithPhoto) {
                foreach ($body['attachments'] ?? [] as $attachment) {
                    if (($attachment['type'] ?? '') !== 'image') {
                        continue;
                    }
                    try {
                        $sent = $max->call('/messages', ['user_id' => $user],
                            Dialog::reply('⠋ Обрабатываю фото…',[[['Отменить обработку',$cancelPayload,'✖️']]])+['notify'=>false]);
                        $progress = $sent['message']['body']['mid'] ?? null;
                    } catch (RuntimeException | JsonException) {
                        // Continue recognition if MAX cannot show a progress message.
                    }
                    break;
                }
            }
            $beforePhoto=$run;
            if(is_string($progress)&&$progress!==''){
                $last=0.0;$frame=0;$disabled=false;
                PhotoProgress::set(static function(string $stage)use($max,&$state,$statePath,$user,$mid,$progress,$cancelPayload,&$last,&$frame,&$disabled):void{
                    $now=microtime(true);
                    if($now-$last<1.8){return;}
                    $last=$now;
                    // Bounded durable queue: do not acknowledge unlimited unrelated updates.
                    if(count($state['pending_updates']??[])<200){
                        try{pollInventoryUpdates($max,$state,$statePath,0);}
                        catch(\RuntimeException|\JsonException){/* OCR remains available during API outages. */}
                    }
                    foreach($state['pending_updates']??[] as $u){
                        if(!PhotoProgress::isCancel($u,$user,$cancelPayload)){continue;}
                        $cid=$u['callback']['callback_id'];
                        $next=$state;
                        $next['seen']['callback:'.$cid]=true;
                        // Keep cancellation durable if the worker dies before rendering the reply.
                        $next['cancelled_photos'][$mid]=true;
                        $next['cancelled_photos']=array_slice($next['cancelled_photos'],-500,null,true);
                        saveMaxInventoryState($statePath,$next);$state=$next;
                        try{$max->call('/answers',['callback_id'=>$cid],['notification'=>'Обработка отменена.'],null,3);}
                        catch(\RuntimeException|\JsonException){}
                        throw new PhotoCancelled();
                    }
                    if(!$disabled){
                        $symbols=['⠋','⠙','⠹','⠸','⠼','⠴','⠦','⠧','⠇','⠏'];
                        try{$max->call('/messages',['message_id'=>$progress],
                            Dialog::reply($symbols[$frame++%count($symbols)].' Обрабатываю фото…'."\n".$stage,
                                [[['Отменить обработку',$cancelPayload,'✖️']]])+['notify'=>false],'PUT',3);}
                        catch(\RuntimeException|\JsonException){$disabled=true;}
                    }
                });
            }
            try {
                if(isset($state['cancelled_photos'][$mid])){throw new PhotoCancelled();}
                $inventory=new Inventory($account,$settings['asset_types']??null);
                if(isset($run['division_entity'])||!empty($run['division_id'])){
                    try{
                        if(!isset($run['division_entity'])){
                            $entity=$inventory->divisionEntityForLocation((int)$run['division_id']);
                            $name=$inventory->selectEntityDivision($entity);
                            // Preserve in-flight inventory and draft; invalidate old browsing cursors.
                            $run['division_entity']=$entity;$run['division_id']=0;
                            foreach(['catalog_navigation','global_navigation','location_navigation','photo_results','division_query'] as $key){unset($run[$key]);}
                            $run['division_name']=$name;
                        }else{
                            $run['division_name']=$inventory->selectEntityDivision((int)$run['division_entity']);
                        }
                    }
                    catch(DomainException $e){
                        // Do not silently widen a removed/inaccessible location scope.
                        if(!preg_match('/\\A\\/division-(?:page|select|entity|search|clear)(?: |$)/',$body['text']??'')&&($body['text']??'')!=='/start'&&(empty($run['division_prompt'])||str_starts_with(trim($body['text']??''),'/')||trim($body['text']??'')==='')){
                            throw new DomainException('Рабочее подразделение недоступно. Выберите его заново.');
                        }
                    }
                }
                $reply = ($body['text'] ?? '') === '/id'
                    ? $dialog->menu("Ваш ID в MAX: $user.", $run)
                    : $dialog->handle($body, $inventory, $run);
            } catch (PhotoCancelled $error) {
                $run=$beforePhoto;
                $rows=[];
                if(isset($run['editor']['revision'])){
                    $rows[]=[['К реквизитам','/label-view '.$run['editor']['revision']]];
                }elseif(isset($run['uuid'])){$rows[]=[['К инвентаризации','/scanner']];}
                else{$rows[]=[['К поиску','/search-menu']];}
                $rows[]=[['Главное меню','/start']];
                $reply=Dialog::reply('✖️ Обработка фото отменена. Реквизиты и данные GLPI не изменены. Можно прислать другое фото.',$rows);
            } catch (DomainException $error) {
                $reply = $dialog->menu($error->getMessage(), $run);
            } catch (PluginMobilescanError $error) {
                if ($error->status >= 500) {
                    throw $error;
                }
                $reply = $dialog->menu($error->getMessage(), $run);
            } finally {
                PhotoProgress::set(null);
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
            unset($next['cancelled_photos'][$mid]);
            $next['seen'] = array_slice($next['seen'], -500, null, true);
            saveMaxInventoryState($statePath, $next);
            $state = $next;
            } catch (Throwable $error) {
                $keep=true;
                throw $error;
            } finally {
                if(!$keep){
                    $next=$state;array_shift($next['pending_updates']);
                    saveMaxInventoryState($statePath,$next);$state=$next;
                }
            }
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
