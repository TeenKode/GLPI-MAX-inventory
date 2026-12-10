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
        foreach ($rows as $row) {
            $buttons[] = array_map(static function (array $button): array {
                [$label, $payload] = $button;
                $icon = $button[2] ?? match (true) {
                    $label === 'Назад' => '⬅️',
                    $label === 'Далее' => '➡️',
                    $label === 'Отмена' => '↩️',
                    str_contains($label, 'поиск'), str_starts_with($label, 'Найти') => '🔎',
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
                return ['type' => 'callback', 'text' => mb_substr("$icon $label", 0, 90), 'payload' => $payload];
            }, $row);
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
            $rows[] = [['Главное меню', '/start']];
        }
        return self::reply($text, $rows);
    }

    private function home(string $text, array $run): array
    {
        $rows = [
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
        return $this->screen(($run['mode'] === 'edit' ? '✏️ Заполнение реквизитов. Найдите существующую карточку имущества.' : '🔎 Поиск имущества.')
            . "\nВведите название, имя в инвентаризации, инвентарный или серийный номер, штрихкод либо ID. Можно отправить фото наклейки.", [
            [['Найти по фотографии', '/search-photo', '📷']],
            [['Выбрать кабинет', '/location-search', '📍']],
            [['Выбрать тип имущества', '/catalog', '🗂️']],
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
            $run['catalog_return'] = '/search-return';
            $rows = [];
            foreach (array_slice($matches, 0, 10) as $asset) {
                $rows[] = [[mb_substr($asset['name'], 0, 45) . ' · ' . $asset['number'],
                    '/catalog-asset ' . $asset['type'] . ' ' . $asset['id'], self::assetIcon($asset['type'])]];
            }
            $rows[] = [['Назад к поиску', '/search-return']];
            return $this->screen($matches ? '🔎 Возможные совпадения по фото. Выберите и сверьте карточку.'
                : 'Совпадений по распознанным номерам и штрихкодам нет. Попробуйте текстовый поиск.', $rows);
        }
        return null;
    }

    public function handle(array $message, Inventory $inventory, array &$run): array
    {
        $text = trim($message['text'] ?? '');
        // Mode switches do not end a running inventory or implicitly save a draft.
        if (in_array($text, ['/start','/help','/search','/edit-data','/inventory','/reports','/search-return'], true)) {
            if (isset($run['editor']) && $run['editor']['values'] !== $run['editor']['original']) {
                $draft = $run['editor'];
                return self::reply('Есть несохранённые реквизиты. Сначала сохраните их или отмените изменения.', [
                    [['Вернуться к реквизитам', '/label-view ' . $draft['revision']]],
                    [['Отменить изменения', '/label-cancel ' . $draft['revision']]],
                ]);
            }
            unset($run['editor'], $run['search_prompt'], $run['matches'], $run['choice'], $run['unknown'], $run['match_policy']);
        }
        if ($text === '/start' || $text === '/help') {
            $run['mode'] = 'home';
            return $this->home('📋 Инвентаризация GLPI. Выберите действие.', $run);
        }
        if (in_array($text, ['/search','/edit-data','/search-return'], true)) {
            if ($text !== '/search-return') { $run['mode'] = $text === '/edit-data' ? 'edit' : 'search'; }
            if (!in_array($run['mode'] ?? '', ['search','edit'], true)) { $run['mode'] = 'search'; }
            unset($run['catalog_query'], $run['catalog_navigation'], $run['catalog_room'], $run['location_query'], $run['location_room'], $run['location_navigation']);
            return $this->searchMenu($run);
        }
        if ($text === '/inventory') {
            $run['mode'] = 'inventory';
            if (isset($run['uuid'])) { return $this->handle(['text'=>'/scanner','mid'=>$message['mid']], $inventory, $run); }
            unset($run['room_query']);
            $text = $message['text'] = '/rooms';
        }
        if ($text === '/reports') {
            $run['mode'] = 'reports';
            $text = $message['text'] = '/check';
        }
        if (($edit = $this->editor->handle($message, $inventory, $run)) !== null) {
            return $edit;
        }
        if ($text === '/search-photo') {
            $run['search_prompt'] = 'catalog';
            return $this->screen('📷 Отправьте фото наклейки. Я предложу совпадающие карточки для сверки.', [[['Назад', '/search-return']]]);
        }
        if (($photo = $this->searchPhoto($message, $inventory, $run)) !== null) { return $photo; }
        if ($text !== '' && !str_starts_with($text, '/') && in_array($run['mode'] ?? '', ['search', 'edit'], true) && !isset($run['search_prompt'])) {
            $run['search_prompt'] = 'catalog';
        }
        if ($text !== '' && !str_starts_with($text, '/') && isset($run['search_prompt'])) {
            $query = mb_substr($text, 0, 100);
            if ($run['search_prompt'] === 'room') {
                $run['room_query'] = $query;
                $text = '/rooms 0';
            } elseif ($run['search_prompt'] === 'location-assets') {
                $run['location_query'] = $query;
                unset($run['location_room'], $run['location_navigation']);
                $text = '/location-assets 0 0';
            } else {
                $run['catalog_query'] = $query;
                $run['catalog_navigation'] = [];
                $text = '/catalog';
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
            if (!in_array($run['mode'] ?? '', ['search','edit','inventory'], true)) { $run['mode'] = 'search'; }
            $run['search_prompt'] = 'location-assets';
            $rows = [];
            foreach ($inventory->rooms(0, 8, '', true) as $id => $name) {
                $rows[] = [[$name, '/catalog-room ' . $id, '📍']];
            }
            $rows[] = [['Назад к поиску', '/search-return']];
            return $this->screen('📍 Выберите кабинет или введите часть его названия / ID.', $rows);
        }
        if ($text === '/rooms-clear') {
            unset($run['room_query']);
            $text = '/rooms 0';
        }
        if ($text === '/catalog-clear') {
            unset($run['catalog_query'], $run['catalog_navigation'], $run['catalog_room']);
            $text = '/catalog';
        }
        if (preg_match('/\A\/catalog-room ([1-9]\d{0,9})\z/', $text, $parts)) {
            $room = (int) $parts[1];
            $inventory->room($room);
            $run['location_room'] = $room;
            unset($run['location_query'], $run['location_navigation']);
            $text = '/location-assets 0 0';
        }
        if ($text === '/mobile-scan') {
            $address = $this->mobileScanUrl !== '' ? $this->mobileScanUrl : 'Адрес веб-сканера не настроен.';
            return $this->screen("🌐 Веб-сканер GLPI Inventory\n$address\nОткройте адрес из сети организации или через VPN.", [[['Назад', '/start']]]);
        }
        if ($text === '/scanner') {
            $run['mode'] = 'inventory';
            $run['catalog_return'] = '/scanner';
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
                $run['mode'] = 'inventory';
                $text = '/report ' . $run['uuid'];
            } else {
                $last = $run['last_report'] ?? null;
                $rows = [[['Начать инвентаризацию', '/rooms']]];
                if (isset($run['last_run'])) {
                    $rows[] = [['Проверено', '/report-list presence 0 last', '✅'], ['Неопознанные наклейки', '/report-list unknown 0 last', '❔']];
                }
                return $this->screen($last ? "Инвентаризация\nПоследний итог: $last" : 'Инвентаризация', $rows, true);
            }
        }
        if (preg_match('/\A\/report-list (presence|unknown) (\d{1,6}) (active|last)\z/', $text, $parts)) {
            [, $kind, $page, $scope] = $parts;
            $selected = $scope === 'last' ? ($run['last_run'] ?? []) : $run;
            if (empty($selected['uuid'])) {
                return $this->menu('Нет проверки для просмотра.', $run);
            }
            $entries = $inventory->reportEntries($selected, $kind, (int) $page * 8);
            $lines = [$kind === 'presence' ? '✅ Найденные активы' : '❔ Неизвестные наклейки'];
            foreach (array_slice($entries, 0, 8) as $row) {
                $lines[] = $kind === 'presence' ? $row['name'] . ' · ID ' . $row['items_id'] : $row['code'];
            }
            if (!$entries) {
                $lines[] = 'Записей нет.';
            }
            $nav = [['Назад', $page > 0 ? "/report-list $kind " . ($page - 1) . " $scope" : '/check']];
            if (count($entries) > 8) {
                $nav[] = ['Далее', "/report-list $kind " . ($page + 1) . " $scope"];
            }
            return $this->screen(implode("\n", $lines), [$nav]);
        }
        if ($text === '/catalog') {
            if (!in_array($run['mode'] ?? '', ['search','edit','inventory'], true)) { $run['mode'] = 'search'; }
            $rows = [];
            $run['catalog_return'] = '/catalog';
            $query = $run['catalog_query'] ?? '';
            $room = ($run['mode'] ?? '') === 'inventory' ? ($run['room'] ?? null) : ($run['catalog_room'] ?? null);
            if ($query !== '') {
                $matches = [];
                foreach (array_keys($inventory->catalogTypes()) as $type) {
                    [$assets] = $inventory->catalogPage($type, 0, $room, $query);
                    foreach ($assets as $id => $name) {
                        $matches[] = [[mb_substr($name, 0, 50) . ' · ' . $type::getTypeName(1) . ' · ' . $id,
                            '/catalog-asset ' . $type . ' ' . $id, self::assetIcon($type)]];
                        if (count($matches) === 8) {
                            break 2;
                        }
                    }
                }
                $rows = $matches;
            }
            $matchingRooms = [];
            if ($query !== '' && $room === null) {
                $matchingRooms = $inventory->rooms(0, 5, $query, true);
                if ($matchingRooms && !$matches) {
                    $run['location_query'] = $query;
                    unset($run['location_room'], $run['location_navigation']);
                    return $this->handle(['text' => '/location-assets 0 0'], $inventory, $run);
                }
                foreach ($matchingRooms as $id => $name) {
                    $rows[] = [[$name . ' · ' . $id, '/catalog-room ' . $id, '📍']];
                }
            }
            $rows[] = [['Текстовый поиск', '/catalog-search', '🔎']];
            $rows[] = [['По кабинету', '/location-search', '📍']];
            if ($query !== '' || isset($run['catalog_room'])) {
                $rows[] = [['Сбросить поиск', '/catalog-clear']];
            }
            foreach (array_keys($inventory->catalogTypes()) as $type) {
                $rows[] = [[$type::getTypeName(2), '/catalog-type ' . $type . ' 0', self::assetIcon($type)]];
            }
            $title = $room === null ? '🗂️ Каталог. Найдите актив или выберите тип.'
                : '🗂️ Каталог · ' . $inventory->room($room) . '. Выберите тип оборудования.';
            if ($query !== '') {
                $title = empty($matches) ? "🔎 Активы по запросу «{$query}» не найдены." : "🔎 Поиск: «{$query}». До 8 совпадений. Выберите тип, чтобы просмотреть остальные.";
                if ($matchingRooms) {
                    $title .= "\n📍 Найдены кабинеты. Выберите кабинет, чтобы посмотреть его оборудование.";
                }
            }
            return $this->screen($title, array_slice($rows, 0, 25), true);
        }
        if ($text === '/catalog-return') {
            $text = $run['catalog_return'] ?? '/catalog';
            if (in_array($text, ['/catalog','/search-return','/scanner'], true)) {
                return $this->handle(['text'=>$text,'mid'=>$message['mid']], $inventory, $run);
            }
        }
        if (preg_match('/\A\/location-assets (\d{1,4}) (\d{1,10})\z/', $text, $parts)) {
            $room = $run['location_room'] ?? null;
            $query = $run['location_query'] ?? '';
            if ($room === null && $query === '') {
                return $this->screen('📍 Сначала задайте расположение.', [[['Активы по расположению', '/location-search', '📍']]]);
            }
            $index = (int) $parts[1];
            $id = (int) $parts[2];
            [$assets, $next, $locations] = $inventory->locationAssets($query, $room, $index, $id);
            $run['catalog_return'] = $text;
            $rows = [];
            if ($room === null && $index === 0 && $id === 0 && $locations > 1) {
                foreach ($inventory->rooms(0, 5, $query, true) as $locationId => $name) {
                    $rows[] = [[$name . ' · ' . $locationId, '/catalog-room ' . $locationId, '📍']];
                }
            }
            foreach ($assets as $asset) {
                $type = $asset['type'];
                $rows[] = [[mb_substr($asset['name'], 0, 60) . ' · ' . $asset['id'],
                    '/catalog-asset ' . $type . ' ' . $asset['id'], self::assetIcon($type)]];
            }
            $navigation = [['Назад', $run['location_navigation']["$index:$id"] ?? '/catalog']];
            if ($next !== null) {
                [$nextIndex, $nextId] = $next;
                $run['location_navigation']["$nextIndex:$nextId"] = $text;
                $run['location_navigation'] = array_slice($run['location_navigation'], -100, null, true);
                $navigation[] = ['Далее', "/location-assets $nextIndex $nextId"];
            }
            $rows[] = $navigation;
            $rows[] = [['Найти другое расположение', '/location-search', '🔎']];
            $label = $room !== null ? $inventory->room($room) : "«{$query}» · местоположений: $locations";
            $hint = $locations === 0 ? 'Местоположения не найдены.'
                : ($assets ? 'Выберите актив.' : 'На этой странице нет доступных активов.');
            return $this->screen("📍 $label\n$hint", $rows);
        }
        if (preg_match('/\A\/catalog-type (\S+) (\d{1,10})\z/', $text, $parts)) {
            $type = $parts[1];
            $cursor = (int) $parts[2];
            $query = $run['catalog_query'] ?? '';
            [$assets, $next] = $inventory->catalogPage($type, $cursor, (($run['mode'] ?? '') === 'inventory' ? ($run['room'] ?? null) : ($run['catalog_room'] ?? null)), $query);
            $run['catalog_return'] = $text;
            $rows = [];
            foreach ($assets as $id => $name) {
                $rows[] = [[$name . ' · ' . $id, '/catalog-asset ' . $parts[1] . ' ' . $id, self::assetIcon($type)]];
            }
            $prev = $run['catalog_navigation'][$type][$cursor] ?? null;
            $navigation = [['Назад', $prev === null ? '/catalog' : '/catalog-type ' . $type . ' ' . $prev]];
            if ($next !== null) {
                $run['catalog_navigation'][$type][$next] = $cursor;
                $run['catalog_navigation'][$type] = array_slice($run['catalog_navigation'][$type], -100, null, true);
                $navigation[] = ['Далее', '/catalog-type ' . $type . ' ' . $next];
            }
            $rows[] = $navigation;
            return $this->screen($assets ? '🗂️ Каталог · ' . $type::getTypeName(2) : '🔎 В этой части каталога нет доступных активов.', $rows);
        }
        if (preg_match('/\A\/catalog-asset (\S+) ([1-9]\d{0,9})\z/', $text, $parts)) {
            $asset = $inventory->catalogAsset($parts[1], (int) $parts[2]);
            if (($run['mode'] ?? '') === 'edit' && $inventory->canEdit($asset['type'], $asset['id'])) {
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
            $rows = [[['Назад к результатам', '/catalog-return']], [['История инвентаризации', '/asset-history ' . $asset['type'] . ' ' . $asset['id'], '🕘']]];
            if ($inventory->canEdit($asset['type'], $asset['id'])) {
                $rows[] = [['Изменить реквизиты / добавить фото', '/label ' . $asset['type'] . ' ' . $asset['id']]];
            }
            if (($run['mode'] ?? '') === 'inventory' && isset($run['uuid']) && $asset['locations_id'] === $run['room'] && $asset['old'] !== '') {
                $run['matches'] = [['type' => $asset['type'], 'id' => $asset['id'], 'name' => $asset['name'], 'number' => $asset['old']]];
                $run['choice'] = substr(hash('sha256', $message['mid']), 0, 8);
                $run['match_policy'] = 2;
                $rows[] = [['Подтвердить наличие', '/found ' . $run['choice'] . '-1'],
                    ['Отмена', '/cancel-match ' . $run['choice'] . ' catalog']];
            }
            return $this->screen(implode("\n", $details), $rows, true);
        }
        if (preg_match('/\A\/asset-history (\S+) ([1-9]\d{0,9})\z/', $text, $parts)) {
            $entries = $inventory->assetHistory($parts[1], (int) $parts[2]);
            $lines = ['🕘 История инвентаризации'];
            foreach ($entries as $row) {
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
            return $this->screen(implode("\n", $lines), [[['Назад', '/catalog-asset ' . $parts[1] . ' ' . $parts[2]]]]);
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
            $rows = [[['Найти кабинет', '/room-search']]];
            if ($query !== '') {
                $rows[0][] = ['Сбросить поиск', '/rooms-clear'];
            }
            foreach (array_slice($rooms, 0, $size, true) as $id => $name) {
                $rows[] = [[$name . ' · ' . $id, '/room ' . $id]];
            }
            $navigation = [['Назад', $page > 0 ? '/rooms ' . ($page - 1) : '/check']];
            if (count($rooms) > $size) {
                $navigation[] = ['Далее', '/rooms ' . ($page + 1)];
            }
            $rows[] = $navigation;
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
            ] + array_intersect_key($run, ['last_report' => true, 'last_run' => true]);
            return $this->handle(['text'=>'/scanner','mid'=>$message['mid']], $inventory, $run);
        }
        if (!isset($run['uuid'])) {
            return $this->menu('Выберите нужное действие в главном меню.', $run);
        }
        if (preg_match('/\A\/remaining (\d{1,6})\z/', $text, $parts)) {
            $run['mode'] = 'inventory';
            $page = (int)$parts[1];
            $progress = $inventory->roomProgress($run, $page * 8);
            $rows = [];
            foreach (array_slice($progress['entries'], 0, 8) as $asset) {
                $rows[] = [[mb_substr($asset['name'],0,45) . ' · ' . ($asset['number'] ?: 'без инв. №'),
                    '/catalog-asset ' . $asset['type'] . ' ' . $asset['id'], self::assetIcon($asset['type'])]];
            }
            $run['catalog_return'] = $text;
            $nav = [['Назад', $page ? '/remaining ' . ($page-1) : '/scanner']];
            if (count($progress['entries']) > 8) { $nav[] = ['Далее', '/remaining ' . ($page+1)]; }
            $rows[] = $nav;
            return $this->screen('📋 Не проверено: ' . $progress['remaining'], $rows);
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
                    'last_run' => ['uuid' => $run['uuid'], 'room' => $run['room']]];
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
            return $this->menu('Неизвестная наклейка записана в журнал инвентаризации.', $run);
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
            : '🔎 Сверьте актив и нажмите «Подтвердить наличие».'];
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
