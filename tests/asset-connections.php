<?php
namespace Glpi\Asset {
    final class Asset_PeripheralAsset {
        public static function getTable(): string { return 'glpi_assets_assets_peripheralassets'; }
    }
}
namespace {
    final class Computer { public static function canView(): bool{return true;} }
    final class Monitor { public static function canView(): bool{return true;} }
    final class Printer { public static function canView(): bool{return true;} }
    final class Peripheral { public static function canView(): bool{return true;} }
    final class HiddenAsset { public static function canView(): bool{return false;} }
    final class PluginMobilescanError extends \RuntimeException { public function __construct(public int $status){parent::__construct('denied');} }
    function plugin_mobilescan_load(string $type,int $id,bool $write=false,bool $requireNumber=true): object {
        if($id===99){throw new PluginMobilescanError(403);}
        return (object)['fields'=>['id'=>$id,'name'=>$type.' '.$id]];
    }
    function plugin_mobilescan_pack(string $type,array $fields,array $types): array {
        return ['type'=>$type,'id'=>$fields['id'],'name'=>$fields['name'],'typeLabel'=>$types[$type]];
    }
    final class FakeDB {
        public array $rows=[];
        public function request(array $q): array{
            if($q['FROM']!=='glpi_assets_assets_peripheralassets'){throw new \RuntimeException('wrong table');}
            return array_values(array_filter($this->rows,static function($row)use($q){foreach($q['WHERE'] as $k=>$v){if($row[$k]!==$v){return false;}}return true;}));
        }
    }
    function check(bool $ok,string $message): void { if(!$ok){throw new \RuntimeException($message);} }
    require __DIR__.'/../mobilescan/src/Inventory.php';
    $DB=new FakeDB();
    function edge(string $a,int $id,string $b,int $bid,int $deleted=0):array{return ['itemtype_asset'=>$a,'items_id_asset'=>$id,'itemtype_peripheral'=>$b,'items_id_peripheral'=>$bid,'is_deleted'=>$deleted];}
    $DB->rows=[edge('Computer',1,'Monitor',2),edge('Computer',1,'Printer',3),edge('Computer',4,'Printer',3),
        edge('Computer',1,'Peripheral',5),edge('Computer',1,'Monitor',2),edge('Computer',1,'Monitor',6,1),
        edge('Computer',1,'Monitor',99),edge('Computer',1,'HiddenAsset',8),edge('Computer',1,'Unknown',9)];
    $r=new \ReflectionClass(\GlpiPlugin\Maxinventory\Inventory::class);
    $inv=$r->newInstanceWithoutConstructor();
    $r->getProperty('types')->setValue($inv,['Computer'=>'Computer','Monitor'=>'Monitor','Printer'=>'Printer','Peripheral'=>'Peripheral','HiddenAsset'=>'Hidden']);
    $keys=static fn($a)=>array_map(static fn($v)=>$v['type'].':'.$v['id'],$a);
    check($keys($inv->connections('Computer',1))===['Monitor:2','Peripheral:5','Printer:3'],'forward, duplicate or rights filtering failed');
    check($keys($inv->connections('Printer',3))===['Computer:1','Computer:4'],'reverse or shared printer failed');
    check($keys($inv->connections('Monitor',2))===['Computer:1'],'monitor reverse failed');
    check($keys($inv->connections('Peripheral',5))===['Computer:1'],'peripheral reverse failed');
    check($inv->connections('Computer',7)===[],'empty list failed');
    echo "Native relation traversal tests passed\n";
}
