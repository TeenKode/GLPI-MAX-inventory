<?php
namespace GlpiPlugin\Mobilescan;

final class Menu {
    public static function getMenuContent(): array {
        if (!\Session::getLoginUserID()) { return []; }
        return [
            'title' => 'Сканер штрихкодов',
            'page' => '/plugins/mobilescan/front/scan.php',
            'icon' => 'ti ti-barcode',
        ];
    }
}
