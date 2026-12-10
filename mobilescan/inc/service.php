<?php
require_once __DIR__ . '/catalog.php';
class PluginMobilescanError extends RuntimeException {
    public function __construct(string $message, public int $status = 400, public array $details = []) { parent::__construct($message); }
}
require_once __DIR__ . '/fields.php';
function plugin_mobilescan_text($value): string { return html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
function plugin_mobilescan_label(string $table, int $id, bool $user = false): string {
    static $cache = [];
    if (!$id && $table !== 'glpi_entities') { return ''; }
    $key = $table . ':' . $id;
    if (!array_key_exists($key, $cache)) {
        if ($user) { $u = new User(); $name = $u->getFromDB($id) ? $u->getFriendlyName() : ''; }
        else { $name = Dropdown::getDropdownName($table, $id); }
        $cache[$key] = plugin_mobilescan_text($name);
    }
    return $cache[$key];
}
function plugin_mobilescan_pack(string $type, array $row, array $types): array {
    $a = ['type' => $type, 'typeLabel' => $types[$type], 'id' => (int) $row['id']];
    foreach (['name' => 'name', 'serial' => 'serial', 'old' => 'otherserial', 'contact' => 'contact', 'contactNumber' => 'contact_num', 'uuid' => 'uuid', 'comment' => 'comment'] as $out => $field) {
        $a[$out] = in_array($out, ['serial','old','uuid']) ? (string) ($row[$field] ?? '') : plugin_mobilescan_text($row[$field] ?? '');
    }
    $a['comment'] = mb_substr($a['comment'], 0, 4000);
    foreach (['entities_id', 'locations_id'] as $field) { $a[$field] = (int) ($row[$field] ?? 0); }
    foreach (['entity' => ['glpi_entities','entities_id'], 'location' => ['glpi_locations','locations_id'], 'manufacturer' => ['glpi_manufacturers','manufacturers_id'], 'status' => ['glpi_states','states_id'], 'group' => ['glpi_groups','groups_id'], 'techGroup' => ['glpi_groups','groups_id_tech'], 'assignedUser' => ['glpi_users','users_id'], 'technician' => ['glpi_users','users_id_tech']] as $out => [$table,$field]) {
        $a[$out] = plugin_mobilescan_label($table, (int) ($row[$field] ?? 0), $table === 'glpi_users');
    }
    $location = new Location();
    $a['room'] = ''; $a['building'] = '';
    if ($a['locations_id'] && $location->getFromDB($a['locations_id'])) {
        $a['room'] = plugin_mobilescan_text($location->fields['room'] ?? '');
        $a['building'] = plugin_mobilescan_text($location->fields['building'] ?? '');
    }
    $a['model'] = ''; $a['assetType'] = '';
    foreach (['computermodels','monitormodels','printermodels','networkequipmentmodels','peripheralmodels','phonemodels','assets_assetmodels'] as $field) {
        if (!empty($row[$field.'_id'])) { $a['model'] = plugin_mobilescan_label('glpi_'.$field, (int) $row[$field.'_id']); }
    }
    foreach (['computertypes','monitortypes','printertypes','networkequipmenttypes','peripheraltypes','phonetypes','assets_assettypes'] as $field) {
        if (!empty($row[$field.'_id'])) { $a['assetType'] = plugin_mobilescan_label('glpi_'.$field, (int) $row[$field.'_id']); }
    }
    global $DB;
    $a['ip'] = ''; $a['mac'] = ''; $a['networkName'] = '';
    $entities = Session::getActiveEntities();
    if ($entities) {
        $ips = []; $macs = []; $ports = []; $names = [];
        foreach ($DB->request(['FROM' => 'glpi_ipaddresses', 'WHERE' => ['mainitemtype' => $type, 'mainitems_id' => $a['id'], 'entities_id' => $entities, 'is_deleted' => 0], 'LIMIT' => 200]) as $ip) { $ips[] = (string) $ip['name']; }
        foreach ($DB->request(['FROM' => 'glpi_networkports', 'WHERE' => ['itemtype' => $type, 'items_id' => $a['id'], 'entities_id' => $entities, 'is_deleted' => 0], 'LIMIT' => 200]) as $port) { $ports[] = (int) $port['id']; if ($port['mac']) { $macs[] = (string) $port['mac']; } }
        if ($ports) {
            foreach ($DB->request(['FROM' => 'glpi_networknames', 'WHERE' => ['itemtype' => 'NetworkPort', 'items_id' => $ports, 'entities_id' => $entities, 'is_deleted' => 0], 'LIMIT' => 200]) as $name) { $names[] = plugin_mobilescan_text($name['name']); }
        }
        $a['ip'] = implode(' ', array_unique($ips)); $a['mac'] = implode(' ', array_unique($macs)); $a['networkName'] = implode(' ', array_unique($names));
    }
    return $a + plugin_mobilescan_labels_get($type, $a['id']);
}
function plugin_mobilescan_load(string $type, int $id, bool $write = false, bool $requireNumber = true) {
    $item = new $type();
    if (!$item->getFromDB($id) || !plugin_mobilescan_matches_definition($item) || !$item->can($id, READ)
        || ($write && !$item->can($id, UPDATE)) || !Session::haveAccessToEntity($item->fields['entities_id'], $item->fields['is_recursive'] ?? false)
        || !empty($item->fields['is_deleted']) || !empty($item->fields['is_template']) || ($requireNumber && !array_key_exists('otherserial', $item->fields))) {
        throw new PluginMobilescanError('Актив недоступен или нет необходимых прав.', 403);
    }
    return $item;
}
function plugin_mobilescan_catalog(string $type, array $input, array $types): array {
    global $DB;
    $after = filter_var($input['after'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($after === false) { throw new PluginMobilescanError('Некорректная страница.'); }
    $entities = Session::getActiveEntities();
    if (!$entities) { return ['assets' => [], 'next' => null]; }
    $item = new $type();
    $where = ['id' => ['>', $after], 'entities_id' => $entities, 'is_deleted' => 0, 'is_template' => 0];
    foreach (['entity' => 'entities_id', 'location' => 'locations_id'] as $filter => $field) {
        if (isset($input[$filter]) && $input[$filter] !== '') {
            $id = filter_var($input[$filter], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($id === false) { throw new PluginMobilescanError('Некорректный фильтр.'); }
            if ($filter === 'entity' && !in_array($id, $entities)) { throw new PluginMobilescanError('Организация недоступна.', 403); }
            $where[$field] = $id;
        }
    }
    if ($item instanceof \Glpi\Asset\Asset) { $where['assets_assetdefinitions_id'] = (int) $type::getDefinition()->getID(); }
    $rows = $DB->request(['FROM' => $item->getTable(), 'WHERE' => $where, 'ORDER' => ['id ASC'], 'LIMIT' => 200]);
    $assets = []; $last = $after; $count = 0;
    foreach ($rows as $row) {
        $last = (int) $row['id']; $count++;
        if (!$item->can($last, READ) || !Session::haveAccessToEntity($row['entities_id'], $row['is_recursive'] ?? false)) { continue; }
        $assets[] = plugin_mobilescan_pack($type, $row, $types);
    }
    return ['assets' => $assets, 'next' => $count === 200 ? $last : null];
}
function plugin_mobilescan_duplicates(string $code, string $type, int $id, array $types): array {
    global $DB;
    $found = []; $entities = Session::getActiveEntities();
    if (!$entities) { return []; }
    foreach ($types as $class => $label) {
        $item = new $class();
        $where = ['otherserial' => $code, 'entities_id' => $entities, 'is_deleted' => 0, 'is_template' => 0];
        if ($item instanceof \Glpi\Asset\Asset) { $where['assets_assetdefinitions_id'] = (int) $class::getDefinition()->getID(); }
        foreach ($DB->request(['FROM' => $item->getTable(), 'WHERE' => $where]) as $row) {
            if ($class === $type && (int) $row['id'] === $id) { continue; }
            if (!$item->can($row['id'], READ) || !Session::haveAccessToEntity($row['entities_id'], $row['is_recursive'] ?? false)) { continue; }
            $found[] = ['type' => $class, 'typeLabel' => $label, 'id' => (int) $row['id'], 'name' => plugin_mobilescan_text($row['name'])];
            if (count($found) >= 20) { return $found; }
        }
    }
    return $found;
}
function plugin_mobilescan_record(array $input, string $kind, ?object $item): array {
    global $DB;
    $uuid = $input['uuid'] ?? '';
    if (!is_string($uuid) || !preg_match('/^[a-f0-9-]{36}$/i', $uuid)) { throw new PluginMobilescanError('Некорректный идентификатор записи.'); }
    $date = null;
    if (!empty($input['created'])) {
        try { $date = (new DateTimeImmutable($input['created']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
        catch (Throwable $e) { throw new PluginMobilescanError('Некорректная дата сканирования.'); }
    }
    $run = $input['run'] ?? '';
    if (in_array($kind, ['presence','unknown']) && (!is_string($run) || !preg_match('/^[a-f0-9-]{36}$/i', $run))) { throw new PluginMobilescanError('Не выбрана инвентаризация.'); }
    $entity = $item ? (int) $item->fields['entities_id'] : (int) ($input['entities_id'] ?? -1);
    if (!in_array($entity, Session::getActiveEntities())) { throw new PluginMobilescanError('Сущность для записи недоступна.', 403); }
    return ['uuid' => $uuid, 'users_id' => (int) Session::getLoginUserID(), 'entities_id' => $entity, 'kind' => $kind,
        'itemtype' => $item ? $item->getType() : '', 'items_id' => $item ? (int) $item->getID() : 0,
        'name' => $item ? mb_substr(plugin_mobilescan_text($item->fields['name']),0,255) : '',
        'code' => $input['code'], 'old_value' => $kind === 'save' ? $input['old'] : ($kind === 'labels' ? $input['oldInventoryBarcode'] : ''), 'run_uuid' => $run,
        'inventory_name' => in_array($kind,['save','labels'])?($input['inventoryName'] ?? ''):'', 'old_inventory_name' => in_array($kind,['save','labels'])?($input['oldInventoryName'] ?? ''):'',
        'inventory_barcode' => in_array($kind,['save','labels'])?($input['inventoryBarcode'] ?? ''):'', 'old_inventory_barcode' => in_array($kind,['save','labels'])?($input['oldInventoryBarcode'] ?? ''):'',
        'run_name' => mb_substr((string) ($input['runName'] ?? ''),0,255), 'date_scanned' => $date, 'date_creation' => gmdate('Y-m-d H:i:s')];
}
function plugin_mobilescan_event_replay(array $record): bool {
    global $DB;
    foreach ($DB->request(['FROM' => 'glpi_plugin_mobilescan_events', 'WHERE' => ['uuid' => $record['uuid']]]) as $old) {
        foreach (['users_id','entities_id','kind','itemtype','items_id','code','old_value','run_uuid','inventory_name','old_inventory_name','inventory_barcode','old_inventory_barcode'] as $field) {
            if ((string) $old[$field] !== (string) $record[$field]) { throw new PluginMobilescanError('Идентификатор уже использован для другой записи.', 409); }
        }
        return true;
    }
    return false;
}
function plugin_mobilescan_submit(array $input, string $kind, array $types): array {
    global $DB;
    if (($input['user'] ?? null) !== (int) Session::getLoginUserID()) { throw new PluginMobilescanError('Очередь принадлежит другому пользователю.', 403); }
    $code = $input['code'] ?? null;
    if (!is_string($code) || (in_array($kind,['save','unknown']) && trim($code) === '') || mb_strlen($code) > 255 || preg_match('/[\x00-\x1F\x7F]/u', $code)) { throw new PluginMobilescanError('Некорректный номер: допустимо до 255 символов.'); }
    if ($kind === 'labels' || ($kind === 'save' && array_key_exists('inventoryName', $input))) {
        foreach (['inventoryName','inventoryBarcode','oldInventoryName','oldInventoryBarcode'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field]) || mb_strlen($input[$field]) > 255 || preg_match('/[\x00-\x1F\x7F]/u',$input[$field])) { throw new PluginMobilescanError('Некорректное поле '.$field); }
        }
    }
    foreach (['created' => 80, 'run' => 36, 'runName' => 255] as $field => $max) {
        if (isset($input[$field]) && (!is_string($input[$field]) || mb_strlen($input[$field]) > $max)) { throw new PluginMobilescanError('Некорректное поле '.$field); }
    }
    $item = null;
    if ($kind !== 'unknown') {
        $type = $input['type'] ?? '';
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_string($type) || !isset($types[$type]) || !$id) { throw new PluginMobilescanError('Неизвестный актив.'); }
        $item = plugin_mobilescan_load($type, $id, in_array($kind,['save','labels']), $kind !== 'labels');
    }
    if ($kind === 'save' && (!isset($input['old']) || !is_string($input['old']) || mb_strlen($input['old']) > 255)) { throw new PluginMobilescanError('Отсутствует прежний номер.'); }
    $record = plugin_mobilescan_record($input, $kind, $item);
    $locked = false; $transaction = false;
    try {
        $result = $DB->doQuery("SELECT GET_LOCK('glpi_mobilescan_write', 10) AS acquired");
        $lock = $DB->fetchAssoc($result);
        if ((int) $lock['acquired'] !== 1) { throw new PluginMobilescanError('Сервер занят. Повторите отправку.', 503); }
        $locked = true;
        $DB->beginTransaction(); $transaction = true;
        if (plugin_mobilescan_event_replay($record)) { $DB->commit(); $transaction = false; return ['ok' => true, 'already' => true]; }
        $already = false;
        if ($kind === 'save') {
            $table = $item->getTable();
            $DB->doQuery("SELECT id FROM `$table` WHERE id = " . (int) $id . ' FOR UPDATE');
            $item = plugin_mobilescan_load($type, $id, true);
            $current = (string) ($item->fields['otherserial'] ?? '');
            $conflicts = plugin_mobilescan_duplicates($code, $type, $id, $types);
            if ($conflicts) { throw new PluginMobilescanError('Этот инвентарный номер уже присвоен другому активу.', 409, ['conflicts' => $conflicts]); }
            $already = $current === $code;
            if (!$already && $current !== $input['old']) { throw new PluginMobilescanError('Номер изменился. Перечитайте карточку и создайте запись заново.', 409, ['current' => $current]); }
            if (!$already && !$item->update(['id' => $id, 'otherserial' => $code])) { throw new RuntimeException('GLPI rejected update'); }
            $item->getFromDB($id);
            if ((string) $item->fields['otherserial'] !== $code) { throw new RuntimeException('GLPI did not preserve the inventory number'); }
        }
        if ($kind === 'labels' || ($kind === 'save' && array_key_exists('inventoryName', $input))) {
            $table = $item->getTable(); $DB->doQuery("SELECT id FROM `$table` WHERE id = ".(int)$id.' FOR UPDATE');
            $item = plugin_mobilescan_load($type,$id,true,$kind !== 'labels');
            plugin_mobilescan_labels_write($item,$input);
        }
        if (!$DB->insert('glpi_plugin_mobilescan_events', $record)) { throw new RuntimeException('Failed to persist audit event'); }
        $DB->commit(); $transaction = false;
        return ['ok' => true, 'already' => $already];
    } finally {
        if ($transaction) { $DB->rollBack(); }
        if ($locked) { $DB->doQuery("SELECT RELEASE_LOCK('glpi_mobilescan_write')"); }
    }
}
function plugin_mobilescan_options(): array {
    global $DB;
    $entities = Session::getActiveEntities();
    $result = ['entities' => [], 'locations' => []];
    foreach ($entities as $id) { $result['entities'][] = ['id' => (int) $id, 'name' => plugin_mobilescan_label('glpi_entities', (int) $id)]; }
    if ($entities) {
        foreach ($DB->request(['FROM' => 'glpi_locations', 'WHERE' => ['entities_id' => $entities], 'ORDER' => ['completename ASC'], 'LIMIT' => 10000]) as $row) {
            $result['locations'][] = ['id' => (int) $row['id'], 'name' => plugin_mobilescan_text($row['completename'] ?: $row['name']), 'entities_id' => (int) $row['entities_id']];
        }
    }
    return $result;
}
