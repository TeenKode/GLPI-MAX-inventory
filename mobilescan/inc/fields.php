<?php
// Shared Fields adapter for the web scanner and MAX. The old labels table is archival only.
function plugin_mobilescan_fields_config(): array {
    global $DB;
    if (!Plugin::isPluginActive('fields')) {
        throw new PluginMobilescanError('Включите плагин Fields.', 503);
    }
    if (!class_exists('PluginFieldsContainer')) { Plugin::load('fields', true); }
    $containers = iterator_to_array($DB->request(['FROM'=>'glpi_plugin_fields_containers','WHERE'=>['name'=>'inv','is_active'=>1]]), false);
    if (count($containers) !== 1) { throw new PluginMobilescanError('Требуется один активный контейнер Fields с системным именем inv.', 503); }
    $c = $containers[0];
    $defs = [];
    foreach ($DB->request(['FROM'=>'glpi_plugin_fields_fields','WHERE'=>['plugin_fields_containers_id'=>(int)$c['id'],'is_active'=>1]]) as $f) { $defs[$f['name']] = $f; }
    foreach (['invnamefield','invbarcodefield'] as $field) {
        if (($defs[$field]['type'] ?? null) !== 'text') { throw new PluginMobilescanError('Проверьте текстовое поле Fields: '.$field, 503); }
    }
    $c['types'] = PluginFieldsToolbox::decodeJSONItemtypes($c['itemtypes']);
    if (!is_array($c['types'])) { throw new PluginMobilescanError('Некорректные типы контейнера Fields.', 503); }
    return $c;
}
function plugin_mobilescan_fields_table(string $type, array $c): ?string {
    global $DB;
    if (!in_array($type,$c['types'],true)) { return null; }
    $table = getTableForItemType(PluginFieldsContainer::getClassname($type,$c['name']));
    if (!preg_match('/^glpi_plugin_fields_[a-z0-9_]+$/D',$table) || !$DB->tableExists($table)
        || !$DB->fieldExists($table,'invnamefield') || !$DB->fieldExists($table,'invbarcodefield')) {
        throw new PluginMobilescanError('Таблица Fields недоступна для '.$type, 503);
    }
    return $table;
}
function plugin_mobilescan_fields_right(array $c): int {
    $profile = (int)($_SESSION['glpiactiveprofile']['id'] ?? 0);
    if (!$profile || !Session::haveAccessToEntity((int)$c['entities_id'],(bool)$c['is_recursive'])) { return 0; }
    return PluginFieldsProfile::getRightOnContainer($profile,(int)$c['id']);
}
function plugin_mobilescan_fields_applies(object $item, array $c): bool {
    $entity = (int)$item->fields['entities_id'];
    $root = (int)$c['entities_id'];
    return $entity === $root || ((bool)$c['is_recursive'] && in_array($entity,array_map('intval',getSonsOf('glpi_entities',$root)),true));
}
function plugin_mobilescan_fields_row(string $type, int $id, array $c, string $table): ?array {
    global $DB;
    $rows = iterator_to_array($DB->request(['FROM'=>$table,'WHERE'=>['itemtype'=>$type,'items_id'=>$id,'plugin_fields_containers_id'=>(int)$c['id']]]),false);
    if (count($rows)>1) { throw new PluginMobilescanError('Дублирующиеся записи Fields.', 409); }
    return $rows[0] ?? null;
}
function plugin_mobilescan_fields_values(?array $row): array {
    return ['inventoryName'=>(string)($row['invnamefield'] ?? ''),'inventoryBarcode'=>(string)($row['invbarcodefield'] ?? '')];
}
function plugin_mobilescan_labels_get(string $type, int $id, ?object $item=null): array {
    $c = plugin_mobilescan_fields_config();
    $table = plugin_mobilescan_fields_table($type,$c);
    if (!$table || plugin_mobilescan_fields_right($c)<READ) { return plugin_mobilescan_fields_values(null); }
    $item ??= plugin_mobilescan_load($type,$id,false,false);
    if (!plugin_mobilescan_fields_applies($item,$c) || !(new PluginFieldsContainerDisplayCondition())->computeDisplayContainer($item,(int)$c['id'])) { return plugin_mobilescan_fields_values(null); }
    return plugin_mobilescan_fields_values(plugin_mobilescan_fields_row($type,$id,$c,$table));
}
// Search by barcode in each generated Fields table, scoped by itemtype AND container.
function plugin_mobilescan_barcode_matches(string $code, array $types): array {
    global $DB;
    if ($code === '' || !Session::getActiveEntities()) { return []; }
    $c = plugin_mobilescan_fields_config();
    if (plugin_mobilescan_fields_right($c)<READ) { return []; }
    $matches = [];
    foreach ($types as $type=>$label) {
        $table = plugin_mobilescan_fields_table($type,$c);
        if (!$table) { continue; }
        foreach ($DB->request(['FROM'=>$table,'WHERE'=>['itemtype'=>$type,'plugin_fields_containers_id'=>(int)$c['id'],'invbarcodefield'=>$code,'entities_id'=>Session::getActiveEntities()]]) as $row) {
            try { $item = plugin_mobilescan_load($type,(int)$row['items_id'],false,false); }
            catch (PluginMobilescanError $e) { if ($e->status===403) { continue; } throw $e; }
            if (!plugin_mobilescan_fields_applies($item,$c) || !(new PluginFieldsContainerDisplayCondition())->computeDisplayContainer($item,(int)$c['id'])) { continue; }
            $matches[] = ['itemtype'=>$type,'items_id'=>(int)$row['items_id']];
        }
    }
    return $matches;
}
function plugin_mobilescan_labels_write(object $item, array $input): void {
    global $DB;
    $type=$item->getType(); $id=(int)$item->getID();
    $c=plugin_mobilescan_fields_config(); $table=plugin_mobilescan_fields_table($type,$c);
    $desired=['inventoryName'=>$input['inventoryName'],'inventoryBarcode'=>$input['inventoryBarcode']];
    $previous=['inventoryName'=>$input['oldInventoryName'],'inventoryBarcode'=>$input['oldInventoryBarcode']];
    // Allow number-only edits when the scanner sends unchanged, empty auxiliary fields.
    if (!$table || !plugin_mobilescan_fields_applies($item,$c) || plugin_mobilescan_fields_right($c)<READ) {
        if ($desired===$previous && $desired===plugin_mobilescan_fields_values(null)) { return; }
        throw new PluginMobilescanError('Дополнительные поля Fields недоступны для этого актива или профиля.',403);
    }
    $cid=(int)$c['id'];
    // Parent asset is already locked by submit(). Also lock the Fields row, so a
    // simultaneous native GLPI edit cannot slip between comparison and update.
    $locked=$DB->doQuery("SELECT * FROM `$table` WHERE items_id=$id AND plugin_fields_containers_id=$cid FOR UPDATE");
    $row=null;
    while ($candidate=$DB->fetchAssoc($locked)) {
        if ($candidate['itemtype']!==$type) { continue; }
        if ($row!==null) { throw new PluginMobilescanError('Дублирующиеся записи Fields.',409); }
        $row=$candidate;
    }
    $current=plugin_mobilescan_fields_values($row);
    if ($current===$desired) { return; }
    if ($current!==$previous) { throw new PluginMobilescanError('Поля инвентаризации уже изменены. Перечитайте карточку.',409); }
    if (plugin_mobilescan_fields_right($c)<=READ || !(new PluginFieldsContainerDisplayCondition())->computeDisplayContainer($item,$cid)) {
        throw new PluginMobilescanError('Нет права на изменение дополнительных полей Fields.',403);
    }
    if ($desired['inventoryBarcode']!=='') {
        $allowed=plugin_mobilescan_field_types();
        foreach (plugin_mobilescan_barcode_matches($desired['inventoryBarcode'],$allowed) as $match) {
            if ($match['itemtype']===$type && $match['items_id']===$id) { continue; }
            throw new PluginMobilescanError('Инвентарный штрихкод уже указан у '.$allowed[$match['itemtype']].' #'.$match['items_id'],409);
        }
    }
    $data=['items_id'=>$id,'itemtype'=>$type,'plugin_fields_containers_id'=>$cid,'entities_id'=>(int)$item->fields['entities_id'],
        'invnamefield'=>$desired['inventoryName'],'invbarcodefield'=>$desired['inventoryBarcode']];
    $statusField=PluginFieldsStatusOverride::getStatusFieldName($type);
    if ($statusField && isset($item->fields[$statusField])) { $data[$statusField]=$item->fields[$statusField]; }
    $filtered=PluginFieldsContainer::removeReadonlyValues($data,$item);
    foreach (['invnamefield','invbarcodefield'] as $field) {
        if ((string)($filtered[$field] ?? '') !== $data[$field]) { throw new PluginMobilescanError('Поле Fields доступно только для чтения.',403); }
    }
    $container=new PluginFieldsContainer();
    if (!$container->getFromDB($cid) || !$container->updateFieldsValues($filtered,$type)) { throw new PluginMobilescanError('Fields отклонил изменение.',409); }
    $saved=plugin_mobilescan_fields_row($type,$id,$c,$table);
    if (!$saved || plugin_mobilescan_fields_values($saved)!==$desired || (int)$saved['entities_id']!==(int)$item->fields['entities_id']) {
        throw new RuntimeException('Fields did not persist exact inventory values');
    }
}
