<?php
// Only classes obtained from GLPI's own active definitions may be instantiated.
function plugin_mobilescan_types(): array {
    global $DB;
    $types = ['Computer' => 'Компьютер', 'Monitor' => 'Монитор', 'Printer' => 'Принтер', 'NetworkEquipment' => 'Сетевое устройство', 'Peripheral' => 'Периферия', 'Phone' => 'Телефон'];
    foreach ($DB->request(['FROM' => 'glpi_assets_assetdefinitions', 'WHERE' => ['is_active' => 1]]) as $row) {
        $definition = new \Glpi\Asset\AssetDefinition();
        if (!$definition->getFromDB($row['id'])) { continue; }
        $class = $definition->getAssetClassName();
        if (class_exists($class) && is_a($class, \Glpi\Asset\Asset::class, true)) {
            $types[$class] = $class::getTypeName(2);
        }
    }
    return $types;
}
function plugin_mobilescan_matches_definition($item): bool {
    return !($item instanceof \Glpi\Asset\Asset)
        || (int) ($item->fields['assets_assetdefinitions_id'] ?? 0) === (int) $item::getDefinition()->getID();
}
function plugin_mobilescan_field_types(): array {
    $types = plugin_mobilescan_types();
    foreach (['Software','Rack','Enclosure','PDU','PassiveDCEquipment','Unmanaged','Cable','CartridgeItem','ConsumableItem'] as $type) {
        if (class_exists($type)) { $types[$type] = $type::getTypeName(2); }
    }
    return $types;
}
