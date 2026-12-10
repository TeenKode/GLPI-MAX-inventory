<?php
namespace Glpi\Asset {
    final class Asset_PeripheralAsset {
        public static function getTable(): string { return 'glpi_assets_assets_peripheralassets'; }
    }
}
namespace {
    final class Session {public static function getActiveEntities():array{return [0,1,2];}}
    function plugin_mobilescan_text($value):string{return (string)$value;}
    final class Computer { public static function canView(): bool{return true;} }
    final class Monitor { public static function canView(): bool{return true;} }
    final class Printer { public static function canView(): bool{return true;} }
    final class Peripheral { public static function canView(): bool{return true;} }
    final class HiddenAsset { public static function canView(): bool{return false;} }
    final class PluginMobilescanError extends \RuntimeException { public function __construct(string $message='denied',public int $status=400){parent::__construct($message);} }
    function plugin_mobilescan_load(string $type,int $id,bool $write=false,bool $requireNumber=true): object {
        if($id===99){throw new PluginMobilescanError('denied',403);}
        return (object)['fields'=>['id'=>$id,'name'=>$type.' '.$id,'locations_id'=>in_array($id,[1,2,5],true)?11:21,'entities_id'=>in_array($id,[1,2,5],true)?1:2]];
    }
    function plugin_mobilescan_pack(string $type,array $fields,array $types): array {
        return ['type'=>$type,'id'=>$fields['id'],'name'=>$fields['name'],'typeLabel'=>$types[$type]];
    }
    final class FakeDB {
        public array $rows=[];
        public function request(array $q): array{
            if($q['FROM']==='glpi_entities'){return [
                ['id'=>0,'entities_id'=>0,'name'=>'Root','completename'=>'Root'],
                ['id'=>1,'entities_id'=>0,'name'=>'School','completename'=>'School'],
                ['id'=>2,'entities_id'=>0,'name'=>'Garden','completename'=>'Garden'],
            ];}
            if($q['FROM']==='glpi_locations'){
                return [
                    ['id'=>10,'entities_id'=>1,'locations_id'=>0,'name'=>'School','completename'=>'School'],
                    ['id'=>11,'entities_id'=>1,'locations_id'=>10,'name'=>'Room 1','completename'=>'School > Room 1'],
                    ['id'=>12,'entities_id'=>1,'locations_id'=>11,'name'=>'Store','completename'=>'School > Room 1 > Store'],
                    ['id'=>20,'entities_id'=>2,'locations_id'=>0,'name'=>'School','completename'=>'School'],
                    ['id'=>21,'entities_id'=>2,'locations_id'=>20,'name'=>'Room 2','completename'=>'Garden > Room 2'],
                ];
            }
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
    check(array_keys($inv->divisions())===[10,11,20],'division menu must exclude leaf rooms');
    check($inv->selectDivision(10)==='School · School · #10','scope label');
    check($inv->inDivision(10)&&$inv->inDivision(11)&&$inv->inDivision(12)&&!$inv->inDivision(21),'scope must contain descendants only');
    check($keys($inv->connections('Computer',1))===['Monitor:2','Peripheral:5'],'cross-division connections leaked');
    check(!$inv->canEdit('Printer',3),'out-of-scope direct editing allowed');
    $inv->selectDivision(0);
    check($inv->canEdit('Printer',3),'scope reset did not restore allowed asset');
    check($inv->divisions()[10]!==$inv->divisions()[20],'same-name location labels indistinguishable');
    check(array_keys($inv->divisionOptions(0,9,'Garden'))===['e:2'],'search must find only entity');
    check(array_keys($inv->divisionOptions())===['e:0','e:1','e:2'],'global menu contains location');
    check($inv->divisionOptions()['e:1']['name']==='School','short entity label');
    check($inv->divisionEntityForLocation(11)===1&&$inv->divisionEntityForLocation(21)===2,'legacy location migration');
    try{$inv->divisionEntityForLocation(999);throw new \RuntimeException('missing location accepted');}catch(\DomainException $e){}
    check($inv->selectEntityDivision(0)==='Root','root entity selection');
    check($inv->selectEntityDivision(1)==='School','entity label');
    check($inv->inDivision(11)&&!$inv->inDivision(21),'entity rooms');
    check(!$inv->canEdit('Printer',3)&&$inv->canEdit('Computer',1),'entity editing isolation');
    $inv->selectDivision(0);
    echo "Native relation traversal and division scope tests passed\n";
}
