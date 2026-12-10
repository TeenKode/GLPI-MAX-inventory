<?php
function plugin_mobilescan_install() {
    global $DB;
    $table = 'glpi_plugin_mobilescan_events';
    if (!$DB->tableExists($table)) {
        $charset = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $DB->doQuery("CREATE TABLE `$table` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid CHAR(36) NOT NULL,
            users_id INT UNSIGNED NOT NULL,
            entities_id INT UNSIGNED NOT NULL,
            kind VARCHAR(16) NOT NULL,
            itemtype VARCHAR(255) NOT NULL DEFAULT '',
            items_id INT UNSIGNED NOT NULL DEFAULT 0,
            name VARCHAR(255) NOT NULL DEFAULT '',
            code VARCHAR(255) NOT NULL DEFAULT '',
            old_value VARCHAR(255) NOT NULL DEFAULT '',
            run_uuid VARCHAR(36) NOT NULL DEFAULT '',
            run_name VARCHAR(255) NOT NULL DEFAULT '',
            date_scanned DATETIME NULL DEFAULT NULL,
            date_creation DATETIME NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY uuid (uuid),
            KEY users_entity (users_id, entities_id), KEY run_uuid (run_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
    foreach (['inventory_name','old_inventory_name','inventory_barcode','old_inventory_barcode'] as $field) {
        if (!$DB->fieldExists($table, $field)) { $DB->doQuery("ALTER TABLE `$table` ADD `$field` VARCHAR(255) NOT NULL DEFAULT ''"); }
    }
    if (!$DB->tableExists('glpi_plugin_mobilescan_photos')) {
        $charset = DBConnection::getDefaultCharset(); $collation = DBConnection::getDefaultCollation();
        $DB->doQuery("CREATE TABLE glpi_plugin_mobilescan_photos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT, uuid CHAR(36) NOT NULL,
            users_id INT UNSIGNED NOT NULL, entities_id INT UNSIGNED NOT NULL,
            itemtype VARCHAR(255) NOT NULL, items_id INT UNSIGNED NOT NULL,
            documents_id INT UNSIGNED NOT NULL, kind VARCHAR(16) NOT NULL,
            sha256 CHAR(64) NOT NULL, date_creation DATETIME NOT NULL,
            PRIMARY KEY(id), UNIQUE KEY uuid(uuid), KEY asset(itemtype,items_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
    // Copy the legacy encrypted MAX configuration without deleting it. The
    // GLPI encryption key is shared by the old and the new plugin context.
    $legacy = Config::getConfigurationValue('plugin:maxinventory', 'settings');
    if ($legacy !== null && Config::getConfigurationValue('plugin:mobilescan', 'settings') === null) {
        $decoded = json_decode((new GLPIKey())->decrypt($legacy) ?? '', true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) { throw new RuntimeException('Invalid legacy MAX settings'); }
        $DB->insert('glpi_configs', ['context'=>'plugin:mobilescan','name'=>'settings','value'=>$legacy]);
    }
    return true;
}
// Keep the audit log when uninstalling: deleting a plugin must not erase an inventory record.
function plugin_mobilescan_uninstall() { return true; }

