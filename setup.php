<?php

function plugin_init_maxinventory(): void
{
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS['csrf_compliant']['maxinventory'] = true;
}

function plugin_version_maxinventory(): array
{
    return [
        'name' => 'MAX Inventory',
        'version' => '0.1.0',
        'author' => 'TeenKode',
        'license' => 'GPLv3+',
        'requirements' => ['glpi' => ['min' => '12.0.0', 'max' => '12.0.99']],
    ];
}

function plugin_maxinventory_check_prerequisites(): bool
{
    return version_compare(GLPI_VERSION, '12.0.0', '>=')
        && version_compare(GLPI_VERSION, '13.0.0', '<');
}

function plugin_maxinventory_check_config(bool $verbose = false): bool
{
    return true;
}
