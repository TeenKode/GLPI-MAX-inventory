<?php
function plugin_init_mobilescan() {
    global $PLUGIN_HOOKS;
    require_once __DIR__ . '/src/Menu.php';
    require_once __DIR__ . '/inc/catalog.php';
    $PLUGIN_HOOKS['csrf_compliant']['mobilescan'] = true;
    $PLUGIN_HOOKS['config_page']['mobilescan'] = 'front/config.php';
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::SECURED_CONFIGS]['mobilescan'] = ['settings'];
    $PLUGIN_HOOKS['menu_toadd']['mobilescan'] = ['tools' => \GlpiPlugin\Mobilescan\Menu::class];
    // Existing sessions otherwise keep the old sidebar until the next login.
    if (!empty($_SESSION['glpiID']) && ($_SESSION['mobilescan_menu_version'] ?? '') !== '0.9.4') {
        unset($_SESSION['glpimenu']);
        $_SESSION['mobilescan_menu_version'] = '0.9.4';
    }
}
function plugin_version_mobilescan() {
    return ['name' => 'GLPI Inventory', 'version' => '0.9.4', 'author' => 'TeenKode',
        'license' => 'GPLv3+', 'requirements' => ['glpi' => ['min' => '12.0.0', 'max' => '12.0.99']]];
}
function plugin_mobilescan_check_prerequisites() { return version_compare(GLPI_VERSION, '12.0.0', '>=') && version_compare(GLPI_VERSION, '13.0.0', '<'); }
function plugin_mobilescan_check_config($verbose = false) { return true; }
