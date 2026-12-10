<?php

namespace GlpiPlugin\Maxinventory;

final class Dialog
{
    private LabelEditor $editor;

    public function __construct(private Max $max, private string $directory, private string $mobileScanUrl = '')
    {
        $this->editor = new LabelEditor($max, $directory);
    }

    public static function reply(string $text, array $rows = []): array
    {
        $buttons = [];
        $legend = [];
        // A MAX inline keyboard does not wrap labels on narrow clients.
        // Keep long actions on their own rows; use compact pagination labels.
        $short = [
            'Предыдущая страница'=>'Пред. стр.',
            'Следующая страница'=>'След. стр.',
            'Изменить реквизиты / добавить фото'=>'Изменить реквизиты',
            'Поиск непроверенного имущества'=>'Поиск непроверенных',
            'Продолжить инвентаризацию'=>'Продолжить проверку',
            'Завершить инвентаризацию'=>'Завершить проверку',
            'Поиск по выбранному типу'=>'Поиск по типу',
            'Отправить фото наклейки'=>'Фото для проверки',
            'Непроверенное имущество'=>'Не проверено',
            'Прикрепить фото имущества'=>'Фото имущества',
            'Прикрепить фото наклейки'=>'Фото наклейки',
            'Прикрепить фото повторно'=>'Повторить прикрепление',
            'Подтвердить и сохранить'=>'Сохранить изменения',
            'Сохранить данные и фото'=>'Сохранить с фото',
        ];
        foreach ($rows as $row) {
            $rendered = [];
            $canPair = count($row) === 2;
            foreach ($row as $button) {
                [$original, $payload] = $button;
                $label = $short[$original] ?? $original;
                $icon = $button[2] ?? match (true) {
                    str_starts_with($original, 'Назад') => '⬅️',
                    $original === 'Предыдущая страница' => '◀️',
                    $original === 'Следующая страница', $original === 'Далее' => '➡️',
                    $original === 'Отмена' => '↩️',
                    str_contains($original, 'поиск'), str_starts_with($original, 'Найти'), str_starts_with($original,'Поиск') => '🔎',
                    str_starts_with($payload, '/finish') => '🏁',
                    str_starts_with($payload, '/report') => '📊',
                    str_starts_with($payload, '/found') => '✅',
                    str_starts_with($payload, '/unknown') => '❔',
                    str_starts_with($payload, '/label-save') => '💾',
                    str_starts_with($payload, '/label-photo'), str_starts_with($payload, '/label-read') => '📷',
                    str_starts_with($payload, '/label') => '🏷️',
                    str_starts_with($payload, '/catalog-asset') => '📦',
                    str_starts_with($payload, '/catalog') => '🗂️',
                    str_starts_with($payload, '/room') => '📍',
                    $payload === '/scanner', $payload === '/scan-photo' => '📷',
                    $payload === '/queue' => '📤',
                    $payload === '/check' => '📋',
                    $payload === '/mobile-scan' => '🌐',
                    $payload === '/start' => '🏠',
                    default => '↩️',
                };
                // Prefix long data-dependent labels with a unique visible number
                // and print the original text in the message, not just the keyboard.
                if (mb_strwidth($label) > 23) {
                    $n = count($legend) + 1;
                    $legend[] = "№$n — " . $original;
                    $prefix = "№$n · ";
                    $label = $prefix . mb_strimwidth($label, 0, 23 - mb_strwidth($prefix), '…');
                    $canPair = false;
                }
                if (mb_strwidth($label) > 11) { $canPair = false; }
                $rendered[] = ['type'=>'callback','text'=>"$icon $label",'payload'=>$payload];
            }
            if ($canPair) { $buttons[]=$rendered; }
            else { foreach ($rendered as $button) { $buttons[]=[$button]; } }
        }
        if ($legend) {
            $details = "\n\n" . implode("\n", $legend);
            // MAX messages have a 4000-character limit. Preserve the numbered
            // legend before the introductory text if the screen is unusually long.
            if (mb_strlen($details) < 4000) {
                $text = mb_substr($text,0,4000-mb_strlen($details)) . $details;
            } else {
                $text = mb_substr($text,0,300) . mb_substr($details,0,3700);
            }
        }
        return ['text' => mb_substr($text, 0, 4000), 'attachments' => $buttons ? [[
            'type' => 'inline_keyboard',
            'payload' => ['buttons' => $buttons],
        ]] : []];
    }

    private static function assetIcon(string $type): string
    {
        $class = strtolower(substr(strrchr('\\' . $type, '\\'), 1));
        return match ($class) {
            'computer' => '💻',
            'monitor' => '🖥️',
            'printer' => '🖨️',
            'networkequipment' => '📡',
            'peripheral' => '🖱️',
            'phone' => '☎️',
            'projectorasset' => '📽️',
            'cameraasset' => '📷',
            'televisionasset' => '📺',
            'basasset' => '🎛️',
            default => '📦',
        };
    }

    public function menu(string $text, array $run): array
    {
        if (($run['mode'] ?? '') === 'inventory' && isset($run['uuid'])) {
            return $this->screen($text, [
                [['Отправить фото наклейки', '/scan-photo'], ['Ввести номер', '/scan-code']],
                [['Непроверенное имущество', '/remaining 0', '📋']],
                [['Ход инвентаризации', '/report ' . $run['uuid']]],
                [['Завершить инвентаризацию', '/finish ' . $run['uuid']]],
            ]);
        }
        return $this->home($text, $run);
    }

    private function screen(string $text, array $rows = [], bool $browser = false, bool $home = false): array
    {

        if (!$home) {
            $hasHome = false;
            foreach ($rows as $row) { foreach ($row as $button) { if ($button[1] === '/start') { $hasHome = true; } } }
            if (!$hasHome) { $rows[] = [['Главное меню', '/start']]; }
        }
        return self::reply($text, $rows);
    }

    private function home(string $text, array $run): array
    {
        $text.="\n🏫 Подразделение: ".($run['division_name']??'Все подразделения');
        $rows = [
            [['Подразделение', '/division-page 0', '🏫']],
            [['Поиск имущества', '/search', '🔎']],
            [['Заполнение реквизитов', '/edit-data', '✏️']],
            [[isset($run['uuid']) ? 'Продолжить инвентаризацию' : 'Инвентаризация', '/inventory', '📋']],
            [['Отчёты', '/reports', '📊']],
        ];
        if (filter_var($this->mobileScanUrl, FILTER_VALIDATE_URL) && str_starts_with($this->mobileScanUrl, 'https://')) {
            $rows[] = [['Веб-сканер', '/mobile-scan', '🌐']];
        }
        return $this->screen($text, $rows, false, true);
    }

    private function searchMenu(array &$run): array
    {
        $run['search_prompt'] = 'catalog';
        $run['filter_back'] = $run['list_screen'] = '/search-menu';
        $run['types_root'] = $run['locations_root'] = '/search-menu';
        return $this->screen(($run['mode'] === 'edit' ? '✏️ Заполнение реквизитов. Найдите существующую карточку имущества.' : '🔎 Поиск имущества.')
            . "\nВведите название, имя в инвентаризации, инвентарный или серийный номер, штрихкод либо ID. Можно отправить фото наклейки.", [
            [['Поиск по тексту','/filter catalog','🔎']],
            [['Найти по фотографии', '/search-photo', '📷']],
            [['Выбрать кабинет', '/locations 0', '📍']],
            [['Выбрать тип имущества', '/types 0', '🗂️']],
            [['Назад', '/start']],
        ]);
    }

    private function searchPhoto(array $message, Inventory $inventory, array &$run): ?array
    {
        if (!in_array($run['mode'] ?? '', ['search', 'edit'], true) || str_starts_with(trim($message['text'] ?? ''), '/')) { return null; }
        foreach ($message['attachments'] ?? [] as $attachment) {
            $url = $attachment['payload']['url'] ?? null;
            if (($attachment['type'] ?? '') !== 'image' || !is_string($url) || $url === '') { continue; }
            try {
                $observed = Labels::inspect($this->max->photo($url), $this->directory);
            } catch (\DomainException | \RuntimeException $e) {
                return $this->screen('Фото не удалось распознать. Пришлите ещё раз или введите номер.', [[['Назад', '/search-return']]]);
            }
            $matches = [];
            foreach ($observed['labelled_numbers'] as $number) {
                foreach ($inventory->find($number, null, 'number', false) as $asset) {
                    $matches[$asset['type'] . ':' . $asset['id']] = $asset;
                }
            }
            foreach ($observed['barcodes'] as $code) {
                foreach ($inventory->find($code, null, 'barcode', false) as $asset) {
                    $matches[$asset['type'] . ':' . $asset['id']] = $asset;
                }
            }
            unset($run['search_prompt']);
            $run['photo_results'] = array_values($matches);
            return $this->photoResults($run, 0);
        }
        return null;
    }

    private function photoResults(array &$run, int $page): array
    {
        $matches = $run['photo_results'] ?? [];
        $run['catalog_return'] = $run['list_screen'] = '/photo-results ' . $page;
        $rows = [];
        foreach (array_slice($matches, $page * 8, 8) as $asset) {
            $rows[] = [[$asset['name'] . ' · ' . $asset['number'],
                '/catalog-asset ' . $asset['type'] . ' ' . $asset['id'], self::assetIcon($asset['type'])]];
        }
        $nav = [];
        if ($page > 0) { $nav[] = ['Предыдущая страница', '/photo-results ' . ($page-1)]; }
        if (count($matches) > ($page+1)*8) { $nav[] = ['Следующая страница', '/photo-results ' . ($page+1)]; }
        if ($nav) { $rows[] = $nav; }
        $rows[] = [['Найти по тексту', '/filter catalog', '🔎'], ['Повторить фото', '/search-photo', '📷']];
        $rows[] = [['Назад', '/search-menu']];
        return $this->screen($matches ? '🔎 Совпадения по фото. Выберите карточку. Страница ' . ($page+1)
            : 'Совпадений по фото нет. Попробуйте текстовый поиск.', $rows);
    }

    private function connectionList(Inventory $inventory,array &$run,string $notice=''): array
    {
        $c=&$run['conn'];$source=$inventory->catalogAsset($c['type'],$c['id']);
        $all=$inventory->connections($c['type'],$c['id']);
        $assets=array_values(array_filter($all,fn($a)=>self::connectionMatches($a,$c['query'])));
        $c['page']=min($c['page'],max(0,(int)ceil(count($assets)/8)-1));
        $page=$c['page'];$rows=[];$lines=['🔗 Соединения · '.$source['name'],
            'Всего: '.count($all).' · Страница '.($page+1).' из '.max(1,(int)ceil(count($assets)/8))];
        if($notice!==''){$lines[]=$notice;}
        if($c['query']!==''){$lines[]='Поиск: '.$c['query'];}
        if(!$assets){$lines[]='Нет доступных соединений.';}
        foreach(array_slice($assets,$page*8,8) as $a){
            $rows[]=[[self::connectionCaption($a),'/conn-open '.$a['type'].' '.$a['id'],self::assetIcon($a['type'])]];
        }
        $nav=[];
        if($page>0){$nav[]=['Предыдущая страница','/conn-page '.($page-1)];}
        if(count($assets)>($page+1)*8){$nav[]=['Следующая страница','/conn-page '.($page+1)];}
        if($nav){$rows[]=$nav;}
        $rows[]=[['Поиск соединений','/conn-search','🔎']];
        if($c['query']!==''){$rows[]=[['Сбросить поиск','/conn-clear']];}
        $rows[]=[['Назад','/conn-source']];
        $run['search_prompt']='connections';
        return $this->screen(implode("\n",$lines),$rows);
    }

    private static function connectionMatches(array $a,string $query): bool
    {
        return $query===''||mb_stripos(implode(' ',[$a['typeLabel'],$a['name'],$a['old'],$a['inventoryName']??'',$a['inventoryBarcode']??'',$a['serial'],$a['id']]),$query)!==false;
    }

    private static function connectionCaption(array $a): string
    {
        $filled=$a['old']!==''&&($a['inventoryName']??'')!==''&&($a['inventoryBarcode']??'')!=='';
        return ($filled?'✓ ':'○ ').$a['typeLabel'].' · '.$a['name'].' · ID '.$a['id'];
    }

    private function workplaceHosts(Inventory $inventory,array &$run): array
    {
        $h=&$run['workplace_hosts'];
        $hosts=array_values(array_filter($inventory->connections($h['type'],$h['id']),static fn($a)=>$a['type']==='Computer'));
        $h['page']=min($h['page'],max(0,(int)ceil(count($hosts)/8)-1));$page=$h['page'];$rows=[];
        foreach(array_slice($hosts,$page*8,8) as $a){$rows[]=[[self::connectionCaption($a),'/workplace-host-open '.$a['id'],'💻']];}
        $nav=[];
        if($page>0){$nav[]=['Предыдущая страница','/workplace-host-page '.($page-1)];}
        if(count($hosts)>($page+1)*8){$nav[]=['Следующая страница','/workplace-host-page '.($page+1)];}
        if($nav){$rows[]=$nav;}
        $rows[]=[['Назад','/workplace-host-back']];
        return $this->screen('Выберите компьютер рабочего места. Страница '.($page+1).' из '.max(1,(int)ceil(count($hosts)/8)),$rows);
    }

    private function workplaceAssets(Inventory $inventory,array $run): array
    {
        $w=$run['workplace'];$source=$inventory->catalogAsset($w['type'],$w['id']);
        $unique=[];
        foreach(array_merge([$source],$inventory->connections($w['type'],$w['id'])) as $a){$unique[$a['type'].':'.$a['id']]=$a;}
        $assets=array_values($unique);
        usort($assets,static function($a,$b)use($run){
            $rank=static fn($v)=>isset($run['workplace_done'][$v['type'].':'.$v['id']])?2:(($v['old']!==''&&($v['inventoryName']??'')!==''&&($v['inventoryBarcode']??'')!=='')?1:0);
            return $rank($a)<=>$rank($b);
        });
        return $assets;
    }

    private function workplaceList(Inventory $inventory,array &$run,string $notice=''): array
    {
        $w=&$run['workplace'];$source=$inventory->catalogAsset($w['type'],$w['id']);$all=$this->workplaceAssets($inventory,$run);
        $done=count(array_filter($all,fn($a)=>isset($run['workplace_done'][$a['type'].':'.$a['id']])));
        $assets=array_values(array_filter($all,fn($a)=>self::connectionMatches($a,$w['query'])));
        $w['page']=min($w['page'],max(0,(int)ceil(count($assets)/8)-1));$page=$w['page'];
        $lines=['📋 Рабочее место · '.$source['name'],'Обработано: '.$done.' из '.count($all),'Страница '.($page+1).' из '.max(1,(int)ceil(count($assets)/8))];
        if($notice!==''){$lines[]=$notice;}
        $rows=[];
        foreach(array_slice($assets,$page*8,8) as $a){
            $can=$inventory->canEdit($a['type'],$a['id']);
            $prefix=isset($run['workplace_done'][$a['type'].':'.$a['id']])?'✅ ':($can?'':'Только чтение: ');
            $rows[]=[[$prefix.self::connectionCaption($a),($can?'/workplace-open ':'/catalog-asset ').$a['type'].' '.$a['id'],self::assetIcon($a['type'])]];
        }
        $nav=[];
        if($page>0){$nav[]=['Предыдущая страница','/workplace-page '.($page-1)];}
        if(count($assets)>($page+1)*8){$nav[]=['Следующая страница','/workplace-page '.($page+1)];}
        if($nav){$rows[]=$nav;}
        $canNext=false;
        foreach($all as $a){if(!isset($run['workplace_done'][$a['type'].':'.$a['id']])&&$inventory->canEdit($a['type'],$a['id'])){$canNext=true;break;}}
        if($canNext){$rows[]=[['Следующее имущество','/workplace-next','➡️']];}
        if($done>0){$rows[]=[['Сбросить отметки','/workplace-reset']];}
        $rows[]=[['Поиск имущества','/workplace-search','🔎']];
        if($w['query']!==''){$rows[]=[['Сбросить поиск','/workplace-clear']];}
        $rows[]=[['Назад','/workplace-back']];
        $run['search_prompt']='workplace';
        return $this->screen(implode("\n",$lines),$rows);
    }

    public function handle(array $message, Inventory $inventory, array &$run): array
    {
        $text = trim($message['text'] ?? '');
        // Division search has its own state and never enters asset search/editor.
        if($text==='/division-search'){
            $run['division_prompt']=true;
            return $this->screen('🔎 Введите название подразделения или ID сущности GLPI.',[[['Назад','/division-page 0']]]);
        }
        if($text==='/division-clear'){
            unset($run['division_query'],$run['division_prompt']);$text='/division-page 0';
        }
        if(!empty($run['division_prompt'])&&$text!==''&&!str_starts_with($text,'/')){
            $run['division_query']=mb_substr($text,0,100);$text='/division-page 0';
        }
        if(str_starts_with($text,'/')){unset($run['division_prompt']);}
        if(preg_match('/\A\/division-page (\d{1,6})\z/',$text,$m)){
            $page=(int)$m[1];$query=$run['division_query']??'';
            $choices=$inventory->divisionOptions($page*8,9,$query);
            $run['division_prompt']=true;
            $rows=[[['Найти подразделение','/division-search','🔎']]];
            if($query!==''){$rows[]=[['Сбросить поиск','/division-clear']];}
            $rows[]=[['Все подразделения','/division-select 0','🏫']];
            foreach(array_slice($choices,0,8,true) as $choice){
                $rows[]=[[$choice['name'].((isset($run['division_entity'])&&(int)$run['division_entity']===$choice['id'])?' ✓':''),'/division-entity '.$choice['id'],'🏫']];
            }
            $nav=[];
            if($page>0){$nav[]=['Предыдущая страница','/division-page '.($page-1)];}
            if(count($choices)>8){$nav[]=['Следующая страница','/division-page '.($page+1)];}
            if($nav){$rows[]=$nav;}
            $rows[]=[['Назад','/start']];
            $title='🏫 Выберите рабочее подразделение.';
            if($query!==''){$title.="\nПоиск: «{$query}»";}
            if(!$choices){$title.="\nСовпадений нет.";}
            return $this->screen($title,$rows);
        }
        if(preg_match('/\A\/division-(select|entity) (\d{1,10})\z/',$text,$m)){
            if(isset($run['uuid'])){return $this->menu('Сначала завершите текущую инвентаризацию.',$run);}
            if(isset($run['editor'])&&($run['editor']['values']!==$run['editor']['original']||isset($run['editor']['ocr_prompt']))){
                return self::reply('Сначала завершите работу с текущими реквизитами.',[[['К реквизитам','/label-view '.$run['editor']['revision']]]]);
            }
            $id=(int)$m[2];$entity=$m[1]==='entity';
            // Old keyboards must not silently restore a location scope.
            if(!$entity&&$id!==0){
                unset($run['division_query'],$run['division_prompt']);
                return $this->handle(['text'=>'/division-page 0','mid'=>$message['mid']],$inventory,$run);
            }
            $name=$entity?$inventory->selectEntityDivision($id):$inventory->selectDivision(0);
            $run=array_intersect_key($run,['last_report'=>true,'last_run'=>true,'division_reports'=>true]);
            $run['mode']='home';$run['division_id']=$entity?0:$id;
            if($entity){$run['division_entity']=$id;}
            if($name!==''){$run['division_name']=$name;}
            return $this->home('Рабочее подразделение выбрано.',$run);
        }
        // Mode switches do not end a running inventory or implicitly save a draft.
        if (in_array($text, ['/start','/help','/search','/edit-data','/inventory','/reports','/search-return'], true)) {
            if (isset($run['editor']) && $run['editor']['values'] !== $run['editor']['original']) {
                $draft = $run['editor'];
                return self::reply('Есть несохранённые реквизиты. Сначала сохраните их или отмените изменения.', [
                    [['Вернуться к реквизитам', '/label-view ' . $draft['revision']]],
                    [['Отменить изменения', '/label-cancel ' . $draft['revision']]],
                ]);
            }
            unset($run['editor'], $run['search_prompt'], $run['matches'], $run['choice'], $run['unknown'], $run['match_policy'],
                $run['conn'], $run['conn_stack'], $run['workplace'], $run['workplace_active'], $run['workplace_hosts'], $run['editor_return']);
        }
        if ($text === '/start' || $text === '/help') {
            $run['mode'] = 'home';
            return $this->home('📋 Инвентаризация GLPI. Выберите действие.', $run);
        }
        if (in_array($text, ['/search','/edit-data','/search-return'], true)) {
            if ($text !== '/search-return') { $run['mode'] = $text === '/edit-data' ? 'edit' : 'search'; }
            if (!in_array($run['mode'] ?? '', ['search','edit'], true)) { $run['mode'] = 'search'; }
            unset($run['catalog_query'], $run['catalog_navigation'], $run['catalog_room'], $run['location_query'], $run['location_room'], $run['location_navigation'],
                $run['type_query'], $run['type_list_query'], $run['type_parent'], $run['location_asset_query'], $run['location_parent'], $run['global_navigation'], $run['photo_results'], $run['filter_back']);
            return $this->searchMenu($run);
        }
        if ($text === '/inventory') {
            $run['mode'] = 'inventory';
            if (isset($run['uuid'])) { return $this->handle(['text'=>'/scanner','mid'=>$message['mid']], $inventory, $run); }
            unset($run['room_query'],$run['remaining_query']);
            $text = $message['text'] = '/rooms';
        }
        if ($text === '/reports') {
            $run['mode'] = 'reports';
            $text = $message['text'] = '/check';
        }
        if (preg_match('/\A\/label \S+ [1-9]\d{0,9}\z/',$text) && !isset($run['editor'])) {
            $run['editor_return']=$run['card_screen'] ?? $run['catalog_return'] ?? '/search-menu';
        }
        // Finish the photo-consent step before changing the current asset.
        if (isset($run['editor']['ocr_prompt']) && preg_match('/\A\/(?:conn(?:-| )|workplace(?:-| ))/',$text)) {
            return $this->editor->handle(['text'=>'/label-view '.$run['editor']['revision'],'mid'=>$message['mid']],$inventory,$run);
        }
        if (($edit = $this->editor->handle($message, $inventory, $run)) !== null) {
            return $edit;
        }
        if (preg_match('/\A\/conn (\S+) ([1-9]\d{0,9})\z/',$text,$m)) {
            $inventory->catalogAsset($m[1],(int)$m[2]);
            $run['conn']=['type'=>$m[1],'id'=>(int)$m[2],'page'=>0,'query'=>'',
                'back'=>$run['editor_return']??$run['catalog_return']??'/search-menu'];
            unset($run['editor_return']);
            return $this->connectionList($inventory,$run);
        }
        if ($text==='/conn-search' && isset($run['conn'])) {
            $run['search_prompt']='connections';
            return $this->screen('Введите название, тип, номер или штрихкод связанного имущества.',[[['Назад','/conn-list']]]);
        }
        if ($text==='/conn-clear' && isset($run['conn'])) {
            $run['conn']['query']='';$run['conn']['page']=0;
            return $this->connectionList($inventory,$run);
        }
        if (isset($run['conn']) && ($text==='/conn-list' || preg_match('/\A\/conn-page (\d{1,6})\z/',$text,$m))) {
            if ($text!=='/conn-list'){$run['conn']['page']=(int)$m[1];}
            return $this->connectionList($inventory,$run);
        }
        if ($text==='/conn-parent' && !empty($run['conn_stack'])) {
            $run['conn']=array_pop($run['conn_stack']);
            return $this->connectionList($inventory,$run);
        }
        if ($text==='/conn-source' && isset($run['conn'])) {
            $source=$run['conn'];unset($run['conn'],$run['editor_return'],$run['search_prompt']);
            $run['catalog_return']=$source['back'];
            return $this->handle(['text'=>'/catalog-asset '.$source['type'].' '.$source['id'],'mid'=>$message['mid']],$inventory,$run);
        }
        if (preg_match('/\A\/conn-open (\S+) ([1-9]\d{0,9})\z/',$text,$m) && isset($run['conn'])) {
            $source=$run['conn'];
            $allowed=false;
            foreach($inventory->connections($source['type'],$source['id']) as $asset){
                if($asset['type']===$m[1] && $asset['id']===(int)$m[2]){$allowed=true;break;}
            }
            if(!$allowed){return $this->connectionList($inventory,$run,'Соединение больше недоступно.');}
            $run['conn_stack'][]=$source;
            $run['conn_stack']=array_slice($run['conn_stack'],-32);
            unset($run['conn'],$run['editor_return'],$run['search_prompt']);
            $run['catalog_return']='/conn-parent';
            return $this->handle(['text'=>'/catalog-asset '.$m[1].' '.$m[2],'mid'=>$message['mid']],$inventory,$run);
        }
        if ($text==='/workplace-host-back' && isset($run['workplace_hosts'])) {
            $h=$run['workplace_hosts'];unset($run['workplace_hosts'],$run['editor_return']);
            $run['catalog_return']=$h['back'];
            return $this->handle(['text'=>'/catalog-asset '.$h['type'].' '.$h['id'],'mid'=>$message['mid']],$inventory,$run);
        }
        if (isset($run['workplace_hosts']) && preg_match('/\A\/workplace-host-page (\d{1,6})\z/',$text,$m)) {
            $run['workplace_hosts']['page']=(int)$m[1];
            return $this->workplaceHosts($inventory,$run);
        }
        if (isset($run['workplace_hosts']) && preg_match('/\A\/workplace-host-open ([1-9]\d{0,9})\z/',$text,$m)) {
            $h=$run['workplace_hosts'];$allowed=false;
            foreach($inventory->connections($h['type'],$h['id']) as $a){
                if($a['type']==='Computer'&&$a['id']===(int)$m[1]){$allowed=true;break;}
            }
            if(!$allowed){return $this->workplaceHosts($inventory,$run);}
            $run['workplace']=['type'=>'Computer','id'=>(int)$m[1],'page'=>0,'query'=>'','back'=>$h['back'],'sourceType'=>$h['type'],'sourceId'=>$h['id']];
            unset($run['workplace_hosts'],$run['workplace_active'],$run['editor_return'],$run['search_prompt']);
            return $this->workplaceList($inventory,$run);
        }
        if (preg_match('/\A\/workplace (\S+) ([1-9]\d{0,9})\z/',$text,$m)) {
            $source=$inventory->catalogAsset($m[1],(int)$m[2]);
            $linked=$inventory->connections($m[1],(int)$m[2]);
            // If a peripheral has several hosts, let the user select the actual workplace.
            if($source['type']!=='Computer'){
                $hosts=array_values(array_filter($linked,static fn($a)=>$a['type']==='Computer'));
                if(count($hosts)>1){
                    $run['workplace_hosts']=['type'=>$m[1],'id'=>(int)$m[2],'page'=>0,'back'=>$run['editor_return']??$run['catalog_return']??'/search-menu'];
                    unset($run['editor_return'],$run['search_prompt']);
                    return $this->workplaceHosts($inventory,$run);
                }
                if(count($hosts)===1){$source=$hosts[0];}
            }
            $run['workplace']=['type'=>$source['type'],'id'=>$source['id'],'page'=>0,'query'=>'',
                'back'=>$run['editor_return']??$run['catalog_return']??'/search-menu',
                'sourceType'=>$m[1],'sourceId'=>(int)$m[2]];
            unset($run['editor_return'],$run['search_prompt'],$run['workplace_active']);
            return $this->workplaceList($inventory,$run);
        }
        if($text==='/workplace-back' && isset($run['workplace'])){
            $w=$run['workplace'];unset($run['workplace'],$run['workplace_active'],$run['editor_return'],$run['search_prompt']);
            $run['catalog_return']=$w['back'];
            return $this->handle(['text'=>'/catalog-asset '.$w['sourceType'].' '.$w['sourceId'],'mid'=>$message['mid']],$inventory,$run);
        }
        if($text==='/workplace-search' && isset($run['workplace'])){
            $run['search_prompt']='workplace';
            return $this->screen('Введите название или реквизиты имущества.',[[['Назад','/workplace-list']]]);
        }
        if($text==='/workplace-reset' && isset($run['workplace'])){
            foreach($this->workplaceAssets($inventory,$run) as $a){unset($run['workplace_done'][$a['type'].':'.$a['id']]);}
            return $this->workplaceList($inventory,$run,'Отметки обработки сброшены. Данные GLPI не изменены.');
        }
        if($text==='/workplace-clear' && isset($run['workplace'])){
            $run['workplace']['query']='';$run['workplace']['page']=0;
            return $this->workplaceList($inventory,$run);
        }
        if(isset($run['workplace']) && ($text==='/workplace-list'||preg_match('/\A\/workplace-page (\d{1,6})\z/',$text,$m))){
            if($text!=='/workplace-list'){$run['workplace']['page']=(int)$m[1];}
            unset($run['workplace_active']);
            return $this->workplaceList($inventory,$run);
        }
        if(isset($run['workplace']) && ($text==='/workplace-next'||preg_match('/\A\/workplace-open (\S+) ([1-9]\d{0,9})\z/',$text,$m))){
            $assets=$this->workplaceAssets($inventory,$run);$selected=null;
            foreach($assets as $asset){
                if(!$inventory->canEdit($asset['type'],$asset['id'])){continue;}
                if($text==='/workplace-next'){
                    if(isset($run['workplace_done'][$asset['type'].':'.$asset['id']])){continue;}
                } elseif($asset['type']!==$m[1]||$asset['id']!==(int)$m[2]){continue;}
                $selected=$asset;break;
            }
            if(!$selected){return $this->workplaceList($inventory,$run,'Нет следующей доступной карточки.');}
            $run['workplace_active']=$selected['type'].':'.$selected['id'];
            $run['catalog_return']=$run['editor_return']='/workplace-list';
            unset($run['search_prompt']);
            return $this->editor->handle(['text'=>'/label '.$selected['type'].' '.$selected['id'],'mid'=>$message['mid']],$inventory,$run);
        }
        if ($text === '/search-menu') {
            if (!in_array($run['mode'] ?? '', ['search','edit'], true)) { $run['mode']='search'; }
            return $this->searchMenu($run);
        }
        if ($text === '/search-photo') {
            $run['search_prompt'] = 'catalog';
            return $this->screen('📷 Отправьте фото наклейки. Я предложу совпадающие карточки для сверки.', [[['Назад', '/search-menu']]]);
        }
        if ($text === '/catalog-return') {
            $text = $run['editor_return'] ?? $run['catalog_return'] ?? '/catalog';
            unset($run['editor_return']);
            return $this->handle(['text'=>$text,'mid'=>$message['mid']], $inventory, $run);
        }
        if (preg_match('/\A\/filter (catalog|types|locations|type|location|remaining|room|report|history)\z/', $text, $parts)) {
            $kind = $parts[1];
            $run['search_prompt'] = $kind;
            $run['filter_back'] = $run['list_screen'] ?? '/search-menu';
            return $this->screen(match ($kind) {
                'types' => '🔎 Введите название типа имущества.',
                'locations','room' => '🔎 Введите название кабинета или его ID.',
                'report' => '🔎 Введите название, код наклейки или ID имущества.',
                'history' => '🔎 Введите дату (ГГГГ-ММ-ДД) или реквизит из записи журнала.',
                default => '🔎 Введите название, имя в инвентаризации, инвентарный или серийный номер, штрихкод либо ID имущества.',
            }, [[['Назад', $run['filter_back']]]]);
        }
        if (preg_match('/\A\/photo-results (\d{1,6})\z/', $text, $parts)) {
            unset($run['search_prompt']);
            $run['list_screen'] = $text;
            return $this->photoResults($run, (int)$parts[1]);
        }
        if (($photo = $this->searchPhoto($message, $inventory, $run)) !== null) { return $photo; }
        if ($text !== '' && !str_starts_with($text, '/') && in_array($run['mode'] ?? '', ['search', 'edit'], true) && !isset($run['search_prompt'])) {
            $run['search_prompt'] = 'catalog';
        }
        if ($text !== '' && !str_starts_with($text, '/') && isset($run['search_prompt'])) {
            $query = mb_substr($text, 0, 100);
            switch ($run['search_prompt']) {
                case 'connections':
                    if(isset($run['conn'])){$run['conn']['query']=$query;$run['conn']['page']=0;return $this->connectionList($inventory,$run);}
                    break;
                case 'workplace':
                    if(isset($run['workplace'])){$run['workplace']['query']=$query;$run['workplace']['page']=0;return $this->workplaceList($inventory,$run);}
                    break;
                case 'room': $run['room_query']=$query; $text='/rooms 0'; break;
                case 'locations':
                case 'location-assets': $run['location_query']=$query; $text='/locations 0'; break;
                case 'types': $run['type_list_query']=$query; $text='/types 0'; break;
                case 'type':
                    $run['type_query']=$query;
                    $run['catalog_navigation']=[];
                    $text='/catalog-type ' . ($run['active_type'] ?? '') . ' 0';
                    break;
                case 'location':
                    $run['location_asset_query']=$query;
                    $run['location_navigation']=[];
                    $text='/location-assets 0 0';
                    break;
                case 'remaining': $run['remaining_query']=$query; $text='/remaining 0'; break;
                case 'report':
                    $run['report_query']=$query;
                    $text='/report-list '.($run['report_kind']??'presence').' 0 '.($run['report_scope']??'last');
                    break;
                case 'history':
                    $run['history_query']=$query;
                    $text='/asset-history '.($run['history_asset']??'').' 0';
                    break;
                default:
                    $run['catalog_query']=$query;
                    $run['global_navigation']=[];
                    $text='/catalog';
            }
        }
        if (str_starts_with($text, '/')) {
            unset($run['search_prompt']);
        }
        if (preg_match('/\A\/cancel-match ([a-f0-9]{8}) (scanner|catalog)\z/', $text, $parts)) {
            if ($parts[1] !== ($run['choice'] ?? null) || ($run['match_policy'] ?? null) !== 2) {
                return $this->menu('⌛ Эта кнопка уже устарела.', $run);
            }
            unset($run['matches'], $run['choice'], $run['match_policy']);
            $text = $parts[2] === 'catalog' ? '/catalog-return' : '/scanner';
        }

        if ($text === '/room-search') {
            if (isset($run['uuid'])) {
                return $this->menu('📍 Сначала завершите текущую проверку.', $run);
            }
            $run['search_prompt'] = 'room';
            return $this->screen('🔎 Введите часть названия кабинета или его ID.', [[['Назад', '/rooms 0']]]);
        }
        if ($text === '/catalog-search') {
            if (!in_array($run['mode'] ?? '', ['search','edit','inventory'], true)) { $run['mode'] = 'search'; }
            $run['search_prompt'] = 'catalog';
            return $this->screen('🔎 Введите название, имя в инвентаризации, инвентарный номер, штрихкод, серийный номер или ID имущества.', [[['Назад', '/search-return']]]);
        }
        if ($text === '/location-search') {
            unset($run['location_query']);
            $text = '/locations 0';
        }
        if ($text === '/locations-clear') { unset($run['location_query']); $text='/locations 0'; }
        if (preg_match('/\A\/locations (\d{1,6})\z/', $text, $parts)) {
            if (!in_array($run['mode'] ?? '', ['search','edit'],true)) { $run['mode']='search'; }
            $page=(int)$parts[1]; $query=$run['location_query'] ?? '';
            $rooms=$inventory->rooms($page*8,9,$query,true);
            $run['list_screen']=$text;
            $run['location_parent']=$text;
            $run['search_prompt']='locations';
            $rows=[[['Найти кабинет','/filter locations','🔎']]];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/locations-clear']]; }
            foreach (array_slice($rooms,0,8,true) as $id=>$name) { $rows[]=[[$name,'/catalog-room '.$id,'📍']]; }
            $nav=[];
            if ($page>0) { $nav[]=['Предыдущая страница','/locations '.($page-1)]; }
            if (count($rooms)>8) { $nav[]=['Следующая страница','/locations '.($page+1)]; }
            if ($nav) { $rows[]=$nav; }
            $rows[]=[['Назад',$run['locations_root'] ?? '/search-menu']];
            return $this->screen('📍 Выберите кабинет. Страница '.($page+1).($query!==''?"\nПоиск: «{$query}»":'').(!$rooms?"\nКабинеты не найдены.":''),$rows);
        }
        if ($text === '/types-clear') { unset($run['type_list_query']); $text='/types 0'; }
        if (preg_match('/\A\/types (\d{1,6})\z/', $text, $parts)) {
            $page=(int)$parts[1]; $query=$run['type_list_query'] ?? '';
            $types=array_filter($inventory->catalogTypes(),static fn($label,$type)=>$query==='' || mb_stripos($type::getTypeName(2).' '.$label,$query)!==false,ARRAY_FILTER_USE_BOTH);
            $run['list_screen']=$text; $run['type_parent']=$text; $run['search_prompt']='types';
            $rows=[[['Найти тип имущества','/filter types','🔎']]];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/types-clear']]; }
            foreach (array_slice($types,$page*8,8,true) as $type=>$label) {
                $rows[]=[[$type::getTypeName(2),'/type-open '.$type,self::assetIcon($type)]];
            }
            $nav=[];
            if ($page>0) { $nav[]=['Предыдущая страница','/types '.($page-1)]; }
            if (count($types)>($page+1)*8) { $nav[]=['Следующая страница','/types '.($page+1)]; }
            if ($nav) { $rows[]=$nav; }
            $rows[]=[['Назад',$run['types_root'] ?? '/search-menu']];
            return $this->screen('🗂️ Типы имущества. Страница '.($page+1).($query!==''?"\nПоиск: «{$query}»":'').(!$types?"\nТипы не найдены.":''),$rows);
        }
        if (preg_match('/\A\/type-open (\S+)\z/', $text, $parts)) {
            $run['active_type']=$parts[1]; unset($run['type_query'],$run['catalog_navigation']);
            $text='/catalog-type '.$parts[1].' 0';
        }
        if ($text === '/type-clear') { unset($run['type_query'],$run['catalog_navigation']); $text='/catalog-type '.($run['active_type']??'').' 0'; }
        if ($text === '/location-clear') { unset($run['location_asset_query'],$run['location_navigation']); $text='/location-assets 0 0'; }
        if ($text === '/remaining-clear') { unset($run['remaining_query']); $text='/remaining 0'; }
        if ($text === '/rooms-clear') {
            unset($run['room_query']);
            $text = '/rooms 0';
        }
        if ($text === '/catalog-clear') {
            unset($run['catalog_query'], $run['catalog_navigation'], $run['catalog_room'], $run['global_navigation']);
            $text = '/catalog';
        }
        if (preg_match('/\A\/catalog-room ([1-9]\d{0,9})\z/', $text, $parts)) {
            $room = (int) $parts[1];
            $inventory->room($room);
            $run['location_room'] = $room;
            unset($run['location_asset_query'], $run['location_navigation']);
            $text = '/location-assets 0 0';
        }
        if ($text === '/mobile-scan') {
            $address = $this->mobileScanUrl !== '' ? $this->mobileScanUrl : 'Адрес веб-сканера не настроен.';
            return $this->screen("🌐 Веб-сканер GLPI Inventory\n$address\nОткройте адрес из сети организации или через VPN.", [[['Назад', '/start']]]);
        }
        if ($text === '/scanner') {
            $run['mode'] = 'inventory';
            $run['catalog_return'] = '/scanner';
            unset($run['search_prompt']);
            if (!isset($run['uuid'])) { return $this->screen('Выберите кабинет для инвентаризации.', [[['Выбрать кабинет', '/rooms']]]); }
            $report = $inventory->report($run);
            return $this->menu('📋 Инвентаризация · ' . $inventory->room($run['room'])
                . "\nПроверено: {$report['present']} из {$report['total']}. Не проверено: {$report['remaining']}."
                . "\nОтправьте фото наклейки или введите номер.", $run);
        }
        if ($text === '/scan-photo' || $text === '/scan-code') {
            $run['mode'] = 'inventory';
            if (!isset($run['uuid'])) { return $this->handle(['text'=>'/inventory','mid'=>$message['mid']], $inventory, $run); }
            return $this->screen($text === '/scan-photo'
                ? '📷 Прикрепите фото наклейки через камеру или галерею MAX.'
                : '🔎 Введите инвентарный или серийный номер одним сообщением.', [[['Назад', '/scanner']]]);
        }
        if ($text === '/queue') {
            return $this->home('Отметки сохраняются сразу. Офлайн-очередь доступна в веб-сканере.', $run);
        }
        if ($text === '/check') {
            if (isset($run['uuid'])) {
                $text = '/report ' . $run['uuid'];
            } else {
                $allowed=isset($run['last_run'])&&$inventory->inDivision((int)$run['last_run']['room']);
                $last = $allowed?($run['last_report']??null):null;
                $rows = [[['Начать инвентаризацию', '/rooms']]];
                if ($allowed) {
                    $rows[] = [['Проверено', '/report-list presence 0 last', '✅'], ['Неопознанные наклейки', '/report-list unknown 0 last', '❔']];
                }
                return $this->screen($last ? "Инвентаризация\nПоследний итог: $last" : 'Инвентаризация', $rows, true);
            }
        }
        if ($text === '/report-clear') {
            unset($run['report_query']);
            $text='/report-list '.($run['report_kind']??'presence').' 0 '.($run['report_scope']??'last');
        }
        if (preg_match('/\A\/report-list (presence|unknown) (\d{1,6}) (active|last)\z/', $text, $parts)) {
            [, $kind, $page, $scope] = $parts;
            $selected = $scope === 'last' ? ($run['last_run'] ?? []) : $run;
            if (empty($selected['uuid'])||!$inventory->inDivision((int)($selected['room']??0))) {
                return $this->menu('Нет проверки для просмотра.', $run);
            }
            $reportKey=$selected['uuid'].':'.$kind;
            if (($run['report_key']??null)!==$reportKey) { unset($run['report_query']); }
            $run['report_key']=$reportKey;
            $run['report_kind']=$kind; $run['report_scope']=$scope;
            $run['list_screen']=$text; $run['search_prompt']='report';
            $query=$run['report_query']??'';
            $entries = $inventory->reportEntries($selected, $kind, (int) $page * 8,$query);
            $lines = [($kind === 'presence' ? '✅ Проверенное имущество' : '❔ Неопознанные наклейки').' · Страница '.((int)$page+1)];
            if ($query!=='') { $lines[]="Поиск: «{$query}»"; }
            foreach (array_slice($entries, 0, 8) as $row) {
                $lines[] = $kind === 'presence' ? $row['name'] . ' · ID ' . $row['items_id'] : $row['code'];
            }
            if (!$entries) {
                $lines[] = 'Записей нет.';
            }
            $nav = [];
            if ($page>0) { $nav[]=['Предыдущая страница',"/report-list $kind ".($page-1)." $scope"]; }
            if (count($entries)>8) { $nav[]=['Следующая страница',"/report-list $kind ".($page+1)." $scope"]; }
            $rows=$nav?[$nav]:[];
            $rows[]=[['Поиск по отчёту','/filter report','🔎']];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/report-clear']]; }
            $rows[]=[['Назад',$scope==='active' ? '/report '.$selected['uuid'] : '/check']];
            return $this->screen(implode("\n",$lines),$rows);
        }
        if ($text === '/catalog') { $text='/catalog-page 0 0'; }
        if (preg_match('/\A\/catalog-page (\d{1,4}) (\d{1,10})\z/', $text, $parts)) {
            if (!in_array($run['mode'] ?? '', ['search','edit','inventory'],true)) { $run['mode']='search'; }
            $index=(int)$parts[1]; $cursor=(int)$parts[2];
            $query=$run['catalog_query'] ?? '';
            $room=($run['mode']??'')==='inventory'?($run['room']??null):null;
            $run['catalog_return']=$run['list_screen']=$text;
            $run['types_root']=$run['locations_root']=$text;
            $run['search_prompt']='catalog';
            [$assets,$next]=$inventory->browseAssets($query,$room,$index,$cursor);
            $rows=[];
            foreach ($assets as $asset) {
                $type=$asset['type'];
                $rows[]=[[$asset['name'].' · '.$type::getTypeName(1).' · '.$asset['id'],
                    '/catalog-asset '.$type.' '.$asset['id'],self::assetIcon($type)]];
            }
            $nav=[]; $key="$index:$cursor";
            if (isset($run['global_navigation'][$key])) { $nav[]=['Предыдущая страница',$run['global_navigation'][$key]]; }
            if ($next!==null) {
                [$ni,$nc]=$next;
                $run['global_navigation']["$ni:$nc"]=$text;
                $run['global_navigation']=array_slice($run['global_navigation'],-100,null,true);
                $nav[]=['Следующая страница',"/catalog-page $ni $nc"];
            }
            if ($nav) { $rows[]=$nav; }
            $rows[]=[['Поиск имущества','/filter catalog','🔎']];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/catalog-clear']]; }
            $rows[]=[['По кабинету','/locations 0','📍'],['По типу','/types 0','🗂️']];
            $rows[]=[['Назад','/search-menu']];
            return $this->screen(($query!==''?"🔎 Поиск: «{$query}»":'🗂️ Имущество').(!$assets?"\nСовпадений на этой странице нет.":''),$rows);
        }
        if (preg_match('/\A\/location-assets (\d{1,4}) (\d{1,10})\z/', $text, $parts)) {
            $room = $run['location_room'] ?? null;
            $query = $run['location_query'] ?? '';
            if ($room === null && $query === '') {
                return $this->screen('📍 Сначала задайте расположение.', [[['Активы по расположению', '/location-search', '📍']]]);
            }
            $index = (int) $parts[1];
            $id = (int) $parts[2];
            $assetQuery=$run['location_asset_query'] ?? '';
            [$assets, $next, $locations] = $inventory->locationAssets($query, $room, $index, $id,$assetQuery);
            $run['catalog_return'] = $run['list_screen'] = $text;
            $run['search_prompt']='location';
            $rows = [];
            if ($room === null && $index === 0 && $id === 0 && $locations > 1) {
                foreach ($inventory->rooms(0, 5, $query, true) as $locationId => $name) {
                    $rows[] = [[$name . ' · ' . $locationId, '/catalog-room ' . $locationId, '📍']];
                }
            }
            foreach ($assets as $asset) {
                $type = $asset['type'];
                $rows[] = [[$asset['name'] . ' · ' . $asset['id'],
                    '/catalog-asset ' . $type . ' ' . $asset['id'], self::assetIcon($type)]];
            }
            $navigation = [];
            if (isset($run['location_navigation']["$index:$id"])) { $navigation[]=['Предыдущая страница',$run['location_navigation']["$index:$id"]]; }
            if ($next !== null) {
                [$nextIndex, $nextId] = $next;
                $run['location_navigation']["$nextIndex:$nextId"] = $text;
                $run['location_navigation'] = array_slice($run['location_navigation'], -100, null, true);
                $navigation[] = ['Следующая страница', "/location-assets $nextIndex $nextId"];
            }
            if ($navigation) { $rows[] = $navigation; }
            $rows[] = [['Поиск в кабинете', '/filter location', '🔎']];
            if ($assetQuery!=='') { $rows[]=[['Сбросить поиск','/location-clear']]; }
            $rows[]=[['Назад',$run['location_parent'] ?? '/locations 0']];
            $label = $room !== null ? $inventory->room($room) : "«{$query}» · местоположений: $locations";
            $hint = $locations === 0 ? 'Местоположения не найдены.'
                : ($assets ? 'Выберите актив.' : 'На этой странице нет доступных активов.');
            return $this->screen("📍 $label\n$hint".($assetQuery!==''?"\nПоиск: «{$assetQuery}»":''), $rows);
        }
        if (preg_match('/\A\/catalog-type (\S+) (\d{1,10})\z/', $text, $parts)) {
            $type = $parts[1];
            $cursor = (int) $parts[2];
            $query = $run['type_query'] ?? '';
            $run['active_type']=$type;
            $run['search_prompt']='type';
            [$assets, $next] = $inventory->catalogPage($type, $cursor, (($run['mode'] ?? '') === 'inventory' ? ($run['room'] ?? null) : ($run['catalog_room'] ?? null)), $query);
            $run['catalog_return'] = $run['list_screen'] = $text;
            $rows = [];
            foreach ($assets as $id => $name) {
                $rows[] = [[$name . ' · ' . $id, '/catalog-asset ' . $parts[1] . ' ' . $id, self::assetIcon($type)]];
            }
            $prev = $run['catalog_navigation'][$type][$cursor] ?? null;
            $navigation = [];
            if ($prev!==null) { $navigation[]=['Предыдущая страница','/catalog-type '.$type.' '.$prev]; }
            if ($next !== null) {
                $run['catalog_navigation'][$type][$next] = $cursor;
                $run['catalog_navigation'][$type] = array_slice($run['catalog_navigation'][$type], -100, null, true);
                $navigation[] = ['Следующая страница', '/catalog-type ' . $type . ' ' . $next];
            }
            if ($navigation) { $rows[] = $navigation; }
            $rows[]=[['Поиск по выбранному типу','/filter type','🔎']];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/type-clear']]; }
            $rows[]=[['Назад',$run['type_parent'] ?? '/types 0']];
            return $this->screen('🗂️ '.$type::getTypeName(2).($query!==''?"\nПоиск: «{$query}»":'').(!$assets?"\nСовпадений на этой странице нет.":''),$rows);
        }
        if (preg_match('/\A\/catalog-asset (\S+) ([1-9]\d{0,9})\z/', $text, $parts)) {
            $asset = $inventory->catalogAsset($parts[1], (int) $parts[2]);
            if (($run['mode'] ?? '') === 'edit' && $inventory->canEdit($asset['type'], $asset['id'])) {
                $run['editor_return']=$run['catalog_return'] ?? '/search-menu';
                return $this->editor->handle(['text'=>'/label ' . $asset['type'] . ' ' . $asset['id'], 'mid'=>$message['mid']], $inventory, $run);
            }
            $details = [
                self::assetIcon($asset['type']) . ' ' . ($asset['name'] ?: $asset['typeLabel']),
                'Имя в GLPI: ' . ($asset['name'] ?: '—'),
                'Имя в инвентаризации: ' . (($asset['inventoryName'] ?? '') ?: '—'),
                'Инвентарный номер: ' . ($asset['old'] ?: '—'),
                'Серийный номер: ' . ($asset['serial'] ?: '—'),
                'Инвентарный штрихкод: ' . (($asset['inventoryBarcode'] ?? '') ?: '—'),
                'Организация: ' . ($asset['entity'] ?: '—'),
                'Местоположение: ' . ($asset['location'] ?: '—'),
            ];
            $run['card_screen']=$text;
            $rows = [[['Назад', '/catalog-return']], [['История инвентаризации', '/asset-history ' . $asset['type'] . ' ' . $asset['id'], '🕘']]];
            if ($inventory->canEdit($asset['type'], $asset['id'])) {
                $rows[] = [['Изменить реквизиты / добавить фото', '/label ' . $asset['type'] . ' ' . $asset['id']]];
            }
            $rows[]=[['Соединения ('.count($inventory->connections($asset['type'],$asset['id'])).')','/conn '.$asset['type'].' '.$asset['id'],'🔗']];
            $rows[]=[['Заполнить рабочее место','/workplace '.$asset['type'].' '.$asset['id'],'📋']];
            if (($run['mode'] ?? '') === 'inventory' && isset($run['uuid']) && $asset['locations_id'] === $run['room'] && $asset['old'] !== '') {
                $run['matches'] = [['type' => $asset['type'], 'id' => $asset['id'], 'name' => $asset['name'], 'number' => $asset['old']]];
                $run['choice'] = substr(hash('sha256', $message['mid']), 0, 8);
                $run['match_policy'] = 2;
                $rows[] = [['Подтвердить наличие', '/found ' . $run['choice'] . '-1'],
                    ['Отмена', '/cancel-match ' . $run['choice'] . ' catalog']];
            }
            return $this->screen(implode("\n", $details), $rows, true);
        }
        if ($text==='/history-clear') {
            unset($run['history_query']); $text='/asset-history '.($run['history_asset']??'').' 0';
        }
        if (preg_match('/\A\/asset-history (\S+) ([1-9]\d{0,9})(?: (\d{1,6}))?\z/', $text, $parts)) {
            $asset=$parts[1].' '.$parts[2];
            if (($run['history_asset']??null)!==$asset) { unset($run['history_query']); }
            $run['history_asset']=$asset;
            $page=(int)($parts[3]??0);
            $run['list_screen']='/asset-history '.$asset.' '.$page;
            $run['search_prompt']='history';
            $query=$run['history_query']??'';
            $entries = $inventory->assetHistory($parts[1], (int) $parts[2],$page*8,$query);
            $lines = ['🕘 История инвентаризации · Страница '.($page+1)];
            if ($query!=='') { $lines[]="Поиск: «{$query}»"; }
            foreach (array_slice($entries,0,8) as $row) {
                $label = match ($row['kind']) {
                    'presence' => 'Найдено',
                    'save' => 'Изменён инвентарный номер',
                    'labels' => 'Изменена наклейка',
                    default => 'Запись инвентаризации',
                };
                $lines[] = $row['date_creation'] . ' UTC · ' . $label;
            }
            if (!$entries) {
                $lines[] = 'Записей нет.';
            }
            $nav=[];
            if ($page>0) { $nav[]=['Предыдущая страница','/asset-history '.$asset.' '.($page-1)]; }
            if (count($entries)>8) { $nav[]=['Следующая страница','/asset-history '.$asset.' '.($page+1)]; }
            $rows=$nav?[$nav]:[];
            $rows[]=[['Поиск в журнале','/filter history','🔎']];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/history-clear']]; }
            $rows[]=[['Назад','/catalog-asset '.$asset]];
            return $this->screen(implode("\n",$lines),$rows);
        }
        if (preg_match('/\A\/rooms(?: (\d{1,6}))?\z/', $text, $parts)) {
            $run['mode'] = 'inventory';
            if (isset($run['uuid'])) {
                return $this->menu('Сначала завершите текущую проверку.', $run);
            }
            $page = (int) ($parts[1] ?? 0);
            $size = 8;
            $query = $run['room_query'] ?? '';
            $rooms = $inventory->rooms($page * $size, $size + 1, $query, true);
            $run['list_screen']=$text;
            $run['search_prompt']='room';
            $rows = [[['Найти кабинет', '/filter room','🔎']]];
            if ($query !== '') {
                $rows[0][] = ['Сбросить поиск', '/rooms-clear'];
            }
            foreach (array_slice($rooms, 0, $size, true) as $id => $name) {
                $rows[] = [[$name . ' · ' . $id, '/room ' . $id]];
            }
            $navigation = [];
            if ($page>0) { $navigation[]=['Предыдущая страница','/rooms '.($page-1)]; }
            if (count($rooms) > $size) {
                $navigation[] = ['Следующая страница', '/rooms ' . ($page + 1)];
            }
            if ($navigation) { $rows[] = $navigation; }
            $rows[]=[['Назад','/start']];
            $title = $rooms ? '📍 Выберите кабинет или место хранения.' : '🔎 Кабинеты не найдены.';
            return $this->screen($query === '' ? $title : "$title Поиск: «{$query}».", $rows);
        }
        if (preg_match('/\A\/room ([1-9]\d{0,9})\z/', $text, $parts)) {
            if (isset($run['uuid'])) {
                return $this->menu('Сначала завершите текущую проверку.', $run);
            }
            $room = (int) $parts[1];
            $name = $inventory->room($room);
            $hash = hash('sha256', $message['mid']);
            $run = [
                'uuid' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($hash, 0, 32), 4)),
                'room' => $room,
                'mode' => 'inventory',
            ] + array_intersect_key($run, ['last_report' => true, 'last_run' => true,'division_id'=>true,'division_name'=>true,'division_entity'=>true]);
            return $this->handle(['text'=>'/scanner','mid'=>$message['mid']], $inventory, $run);
        }
        if (!isset($run['uuid'])) {
            return $this->menu('Выберите нужное действие в главном меню.', $run);
        }
        if (preg_match('/\A\/remaining (\d{1,6})\z/', $text, $parts)) {
            $run['mode'] = 'inventory';
            $page = (int)$parts[1];
            $query=$run['remaining_query'] ?? '';
            $progress = $inventory->roomProgress($run, $page * 8,$query);
            $run['search_prompt']='remaining';
            $run['list_screen']=$text;
            $rows = [];
            foreach (array_slice($progress['entries'], 0, 8) as $asset) {
                $rows[] = [[$asset['name'] . ' · ' . ($asset['number'] ?: 'без инв. №'),
                    '/catalog-asset ' . $asset['type'] . ' ' . $asset['id'], self::assetIcon($asset['type'])]];
            }
            $run['catalog_return'] = $text;
            $nav = [];
            if ($page>0) { $nav[]=['Предыдущая страница','/remaining '.($page-1)]; }
            if (count($progress['entries'])>8) { $nav[]=['Следующая страница','/remaining '.($page+1)]; }
            if ($nav) { $rows[]=$nav; }
            $rows[]=[['Поиск непроверенного имущества','/filter remaining','🔎']];
            if ($query!=='') { $rows[]=[['Сбросить поиск','/remaining-clear']]; }
            $rows[]=[['Назад','/scanner']];
            return $this->screen('📋 Не проверено: '.$progress['remaining'].($query!==''?"\nПоиск: «{$query}»":''),$rows);
        }
        if (preg_match('/\A\/(finish|finish-confirm|report)(?: ([a-f0-9-]{36}))?\z/', $text, $parts)) {
            if (isset($parts[2]) && $parts[2] !== $run['uuid']) {
                return $this->menu('Эта кнопка относится к предыдущей проверке.', $run);
            }
            $report = $inventory->report($run);
            $room = $inventory->room($run['room']);
            if ($parts[1] === 'finish') {
                return $this->screen("Завершить инвентаризацию: $room?\nПроверено: {$report['present']} из {$report['total']}. Не проверено: {$report['remaining']}. Неопознанных наклеек: {$report['unknown']}.", [
                    [['Подтвердить завершение', '/finish-confirm ' . $run['uuid'], '🏁']],
                    [['Продолжить инвентаризацию', '/scanner', '↩️']],
                ]);
            }
            $finished = $parts[1] === 'finish-confirm';
            if ($finished) {
                $run = ['mode'=>'reports', 'last_report' => "$room. Проверено: {$report['present']} из {$report['total']}. Не проверено: {$report['remaining']}. Неопознанные наклейки: {$report['unknown']}.",
                    'last_run' => ['uuid' => $run['uuid'], 'room' => $run['room']]] + array_intersect_key($run,['division_id'=>true,'division_name'=>true,'division_entity'=>true]);
            }
            $title = $finished ? 'Инвентаризация завершена' : 'Текущая инвентаризация';
            $scope = $finished ? 'last' : 'active';
            $rows = [[['Проверено', "/report-list presence 0 $scope", '✅'], ['Неопознанные наклейки', "/report-list unknown 0 $scope", '❔']]];
            if (!$finished) { $rows[] = [['Непроверенное имущество', '/remaining 0', '📋']]; }
            $rows[] = $finished ? [['Начать инвентаризацию', '/inventory']] : [['Продолжить инвентаризацию', '/scanner']];
            if (!$finished) { $rows[] = [['Завершить инвентаризацию', '/finish ' . $run['uuid']]]; }
            return $this->screen("$title: $room.\nПроверено: {$report['present']} из {$report['total']}. Не проверено: {$report['remaining']}. Неопознанных наклеек: {$report['unknown']}.", $rows);
        }
        if (preg_match('/\A\/unknown ([a-f0-9]{8})\z/', $text, $parts)) {
            if (($run['mode'] ?? '') !== 'inventory') { return $this->home('Сначала продолжите инвентаризацию.', $run); }
            $unknown = $run['unknown'] ?? [];
            if ($parts[1] !== ($unknown['choice'] ?? null)) {
                return $this->menu('Выбор устарел. Пришлите номер или фото ещё раз.', $run);
            }
            $inventory->recordUnknown($run, $unknown['code'], $unknown['choice']);
            unset($run['unknown']);
            return $this->menu('Неопознанная наклейка записана в журнал инвентаризации.', $run);
        }
        if (preg_match('/\A\/found ([a-f0-9]{8})-(10|[1-9])\z/', $text, $parts)) {
            if (($run['mode'] ?? '') !== 'inventory') { return $this->home('Сначала продолжите инвентаризацию.', $run); }
            $asset = $run['matches'][(int) $parts[2] - 1] ?? null;
            if (!$asset || ($run['match_policy'] ?? null) !== 2 || $parts[1] !== ($run['choice'] ?? null)) {
                return $this->menu('Выбор устарел. Пришлите номер или фото ещё раз.', $run);
            }
            $inventory->mark($run, $asset);
            unset($run['matches'], $run['choice']);
            $report = $inventory->report($run);
            return $this->menu('✅ Наличие подтверждено: ' . $asset['name']
                . ".\nПроверено: {$report['present']} из {$report['total']}. Не проверено: {$report['remaining']}.\nПришлите следующую наклейку.", $run);
        }
        if (str_starts_with($text, '/')) {
            return $this->menu('Пришлите фото наклейки или инвентарный номер.', $run);
        }

        if (($run['mode'] ?? '') !== 'inventory') {
            return $this->home('Выберите поиск, заполнение реквизитов или инвентаризацию.', $run);
        }
        unset($run['matches'], $run['choice'], $run['unknown'], $run['match_policy']);
        $photo = null;
        foreach ($message['attachments'] ?? [] as $attachment) {
            if (($attachment['type'] ?? '') === 'image') {
                $photo = $attachment['payload']['url'] ?? '';
                break;
            }
        }
        $codes = [$text];
        $photoMatch = false;
        if ($photo !== null && $text === '') {
            try {
                $observed = Labels::inspect($this->max->photo($photo), $this->directory);
                $result = $this->photoMatches($observed, $inventory, $run['room']);
                if (is_string($result)) {
                    return $this->menu($result, $run);
                }
                $matches = $result;
                $photoMatch = true;
            } catch (\DomainException $error) {
                return $this->menu($error->getMessage(), $run);
            } catch (\RuntimeException) {
                return $this->menu('Фото не удалось получить или прочитать. Пришлите его ещё раз либо введите номер.', $run);
            }
        }
        if (!$photoMatch && (!$codes || $codes === [''])) {
            return $this->menu('Номер не распознан. Сфотографируйте наклейку крупнее или введите номер вручную.', $run);
        }

        if (!$photoMatch) {
            $matches = [];
            foreach ($codes as $code) {
                foreach ($inventory->find($code, $run['room'], 'identity') as $asset) {
                    $matches[$asset['type'] . ':' . $asset['id']] = $asset;
                }
                if (!$matches && $inventory->find($code, $run['room'], 'barcode')) {
                    return $this->menu('⚠️ Этот код найден как штрихкод. Сверьте строку «инв. №» на наклейке и введите инвентарный номер вручную.', $run);
                }
            }
        }
        if (!$matches) {
            if (count($codes) === 1) {
                $choice = substr(hash('sha256', $message['mid']), 0, 8);
                $run['unknown'] = ['choice' => $choice, 'code' => reset($codes)];
                return $this->screen('В выбранном кабинете нет доступного актива с таким инвентарным или серийным номером.', [
                    [['Неизвестная наклейка', '/unknown ' . $choice]],
                    [['Завершить инвентаризацию', '/finish ' . $run['uuid']]],
                ]);
            }
            return $this->menu('В выбранном кабинете нет доступного актива с таким номером или штрихкодом.', $run);
        }
        if (count($matches) > 10) {
            return $this->menu('Слишком много совпадений. Введите точный инвентарный номер.', $run);
        }
        $run['catalog_return'] = '/scanner';
        $run['matches'] = array_values($matches);
        $run['choice'] = substr(hash('sha256', $message['mid']), 0, 8);
        $run['match_policy'] = 2;
        $lines = [$photoMatch ? '🔎 Инвентарный номер и штрихкод на фото совпали с карточкой GLPI. Сверьте актив перед отметкой.'
            : '🔎 Сверьте имущество и нажмите «Подтвердить наличие».'];
        $rows = [];
        foreach ($run['matches'] as $index => $asset) {
            $number = $index + 1;
            $name = mb_substr($asset['name'], 0, 140);
            $inventoryNumber = mb_substr($asset['number'], 0, 80) ?: '—';
            $serial = mb_substr($asset['serial'] ?? '', 0, 80) ?: '—';
            $lines[] = self::assetIcon($asset['type']) . " $number. {$asset['label']} $name, инв. $inventoryNumber, сер. $serial";
            $rows[] = [[count($matches) === 1 ? 'Подтвердить наличие' : "Подтвердить №$number", "/found {$run['choice']}-$number"]];
        }
        $rows[] = [['Отмена', "/cancel-match {$run['choice']} scanner"]];
        if (count($run['matches']) === 1) {
            $asset = $run['matches'][0];
            if ($inventory->canEdit($asset['type'], $asset['id'])) {
                $rows[] = [['Изменить реквизиты / добавить фото', '/label ' . $asset['type'] . ' ' . $asset['id']]];
            }
        }
        $rows[] = [['Завершить инвентаризацию', '/finish ' . $run['uuid']]];
        return $this->screen(implode("\n", $lines), $rows);
    }

    private function photoMatches(array $observed, Inventory $inventory, int $room): array|string
    {
        $numbers = $observed['labelled_numbers'];
        $barcodes = $observed['barcodes'];
        if (count($numbers) !== 1) {
            $reason = $numbers ? 'На фото прочитано несколько инвентарных номеров.'
                : ($barcodes ? 'Штрихкод прочитан, но строка «инв. №» не распознана уверенно.' : 'Инвентарный номер не распознан уверенно.');
            return "⚠️ $reason Введите инвентарный номер вручную или пришлите фото наклейки крупнее.";
        }
        $assets = $inventory->find($numbers[0], $room, 'number');
        if (count($assets) !== 1) {
            return '⚠️ Для номера «' . $numbers[0] . '» нет однозначного совпадения в выбранном кабинете. Сверьте номер и введите его вручную.';
        }
        $asset = $assets[0];
        if (!$barcodes || $asset['barcode'] === '') {
            return '⚠️ Инвентарный номер прочитан, но подтвердить штрихкод по карточке GLPI не удалось. Сверьте номер на наклейке и введите его вручную.';
        }
        if (count($barcodes) !== 1 || $barcodes[0] !== $asset['barcode']) {
            return '⚠️ Штрихкод на фото расходится со штрихкодом в карточке или на фото несколько штрихкодов. Сверьте наклейку и GLPI.';
        }
        if ($inventory->barcodeConflict($barcodes[0], $asset)) {
            return '⚠️ Штрихкод связан с несколькими карточками GLPI. Сверьте строку «инв. №» и введите номер вручную.';
        }
        $asset['photo_barcode'] = $barcodes[0];
        return [$asset];
    }
}
