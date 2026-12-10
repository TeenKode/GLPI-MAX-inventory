<?php
// Isolated dialog test: no GLPI database or MAX network is used.
namespace GlpiPlugin\Maxinventory;

final class TestAsset {
    public static function getTypeName(int $n): string { return 'Компьютер'; }
}
final class Max {
    public function photo(string $url): string { return 'photo'; }
}
final class Labels {
    public static function inspect(string $bytes, string $dir): array {
        return ['labelled_numbers'=>['12345'],'numbers'=>['12345'],'barcodes'=>['54321'],'text'=>"Компьютер учителя\nИнв. № 12345"];
    }
}
final class Inventory {
    public array $calls = [];
    public function divisionOptions(int $offset=0,int $limit=9,string $query=''):array{
        $items=[['name'=>'Школа','id'=>3,'entity'=>true],['name'=>'Детский сад','id'=>4,'entity'=>true]];
        return array_values(array_filter($items,fn($v)=>$query===''||mb_stripos($v['name'],$query)!==false));
    }
    public function selectEntityDivision(int $id):string{return $id===3?'Школа':'Детский сад';}
    public function selectDivision(int $id):string{return $id===3?'Школа':'';}
    public function inDivision(int $room):bool{return true;}
    public array $saved = [];
    public array $attached = [];
    public function catalogTypes(): array { return [TestAsset::class=>'Компьютер']; }
    public function catalogPage(string $type,int $cursor,$room,string $query): array {
        $this->calls[]=['catalog',$room,$query]; return [[7=>'PC-7'],null];
    }
    public function browseAssets(string $query,$room,int $index,int $after): array {
        [$assets]=$this->catalogPage(TestAsset::class,$after,$room,$query);
        return [array_map(static fn($id,$name)=>['id'=>$id,'name'=>$name,'type'=>TestAsset::class],array_keys($assets),array_values($assets)), $after===0?[0,7]:null];
    }
    public function locationAssets(string $query,?int $room,int $index,int $after,string $assetQuery=''): array {
        [$rows,$next]=$this->browseAssets($assetQuery,$room,$index,$after);
        return [$rows,$next,1];
    }
    public function rooms(int $offset,int $limit,string $query='',bool $entity=false): array {
        $all=[];for($i=1;$i<=20;$i++){ $all[$i]='Кабинет '.$i; }
        return array_slice(array_filter($all,static fn($name)=>$query===''||str_contains($name,$query)),$offset,$limit,true);
    }
    public function room(int $id): string { return 'Кабинет ' . $id; }
    public function catalogAsset(string $type,int $id): array {
        return ['type'=>$type,'id'=>$id,'name'=>'PC-7','typeLabel'=>'Компьютер','old'=>'12345',
            'serial'=>'SERIAL','inventoryBarcode'=>'54321','inventoryName'=>'Компьютер учителя',
            'entity'=>'Школа','location'=>'Кабинет 2','locations_id'=>2];
    }
    public function connections(string $type,int $id): array {
        $ids=$id===7?range(8,17):[7];
        return array_map(fn($id)=>$this->catalogAsset($type,$id),$ids);
    }
    public function canEdit(string $type,int $id): bool { return true; }
    public function labelDraft(string $type,int $id): array {
        $v=['number'=>'111','inventoryBarcode'=>'','inventoryName'=>''];
        return ['type'=>$type,'id'=>$id,'name'=>'PC-7','values'=>$v,'original'=>$v,'has_number'=>true];
    }
    public function saveLabel(array $draft,string $event): void { $this->saved[]=$draft['values']; }
    public function attachPhoto(array $draft,string $kind,string $bytes,string $event,string $directory): array {
        $already=(bool)$this->attached;
        $this->attached[]=$kind;
        return ['ok'=>true,'already'=>$already,'documentId'=>17];
    }
    public function find(string $code,?int $room,string $by='either',bool $requireNumber=true): array {
        $this->calls[]=['find',$room,$by,$requireNumber];
        return [['type'=>TestAsset::class,'id'=>7,'name'=>'PC-7','number'=>'12345']];
    }
    public function assetHistory(string $type,int $id,int $offset=0,string $query=''): array {
        $this->calls[]=['history',$offset,$query];
        return array_fill(0,$offset===0?9:1,['kind'=>'save','date_creation'=>'2026-12-10']);
    }
    public function reportEntries(array $run,string $kind,int $offset,string $query=''): array {
        $this->calls[]=['report',$offset,$query];
        return array_fill(0,$offset===0?9:1,['name'=>'PC-7','items_id'=>7,'code'=>'12345']);
    }
    public function report(array $run): array { return ['present'=>2,'total'=>5,'remaining'=>3,'unknown'=>0]; }
    public function roomProgress(array $run,int $offset=0,string $query=''): array {
        return $this->report($run)+['entries'=>[['type'=>TestAsset::class,'id'=>7,'name'=>'PC-7','number'=>'12345']]];
    }
}
require __DIR__ . '/../mobilescan/src/LabelEditor.php';
require __DIR__ . '/../mobilescan/src/Dialog.php';

function check(bool $condition,string $message): void {
    if (!$condition) { throw new \RuntimeException($message); }
}
function payloads(array $reply): array {
    $out=[];
    foreach ($reply['attachments'][0]['payload']['buttons'] ?? [] as $row) {
        foreach ($row as $button) { $out[]=$button['payload']; }
    }
    return $out;
}
function click(array $reply,string $prefix): string {
    foreach (payloads($reply) as $p) { if (str_starts_with($p,$prefix)) { return $p; } }
    throw new \RuntimeException('No button: ' . $prefix);
}
$inv=new Inventory();
$dialog=new Dialog(new Max(),sys_get_temp_dir(),'https://example.org/scan');
$uuid='12345678-1234-1234-1234-123456789abc';
$run=['uuid'=>$uuid,'room'=>2];
$mid=0;
$send=function(string $text,array $attachments=[]) use ($dialog,$inv,&$run,&$mid): array {
    $reply=$dialog->handle(['text'=>$text,'mid'=>(string)++$mid,'attachments'=>$attachments],$inv,$run);
    foreach ($reply['attachments'][0]['payload']['buttons'] ?? [] as $row) {
        check(count($row)<=2,'Too many buttons on one row: '.$text);
        foreach ($row as $button) {
            check(mb_strwidth($button['text']) <= (count($row)>1?15:27),'Oversized button: '.$button['text']);
        }
    }
    return $reply;
};
$home=$send('/start');
check(payloads($home)===['/division-page 0','/search','/edit-data','/inventory','/reports','/mobile-scan'],'home has duplicate or missing buttons');
check($run['uuid']===$uuid,'home cleared running inventory');
$send('/search');
$results=$send('54321');
check($inv->calls[0]===['catalog',null,'54321'],'search restricted to active room');
$card=$send(click($results,'/catalog-asset '));
check(str_contains($card['text'],'Имя в инвентаризации: Компьютер учителя'),'missing inventory name');
check(!str_contains(implode(' ',payloads($card)),'/found'),'ordinary search must not mark presence');
$send('/edit-data');
$results=$send('PC-7');
$editor=$send(click($results,'/catalog-asset '));
check(isset($run['editor']),'edit mode did not open editor');
$photos=[];
foreach ($editor['attachments'][0]['payload']['buttons'] as $row) {
    foreach ($row as $button) {
        if (str_starts_with($button['payload'],'/label-photo ')) {
            check(count($row)===1,'Photo buttons must occupy separate rows');
            $photos[]=$button['text'];
        }
    }
}
check(count($photos)===2 && str_contains($photos[0],'Фото имущества') && str_contains($photos[1],'Фото наклейки'),'Photo labels not distinguishable');
$send(click($editor,'/label-all '));
$photo=$send('',[['type'=>'image','payload'=>['url'=>'https://example.org/image']]]);
foreach (['number','inventoryBarcode','inventoryName'] as $field) {
    $button=null;
    foreach (payloads($photo) as $p) {
        if (str_starts_with($p,'/label-use-ocr ') && str_ends_with($p,' '.$field)) { $button=$p; break; }
    }
    check($button!==null,'missing OCR choice for '.$field);
    $choices=$send($button);
    $photo=$send(click($choices,'/label-choose '));
}
check(!$inv->saved,'OCR saved without confirmation');
$blocked=$send('/start');
check(str_contains($blocked['text'],'несохранённые'),'dirty draft was discarded');
$editor=$send(click($blocked,'/label-view '));
$saved=$send(click($editor,'/label-save '));
check($inv->saved===[['number'=>'12345','inventoryBarcode'=>'54321','inventoryName'=>'Компьютер учителя']],'one photo did not fill all three fields');
check($run['uuid']===$uuid,'saving label ended inventory');
check(!$inv->attached,'OCR attached without consent');
check(isset($run['editor']['bulk_photo']),'OCR link lost after saving fields');
check(str_contains($saved['text'],'Прикрепить фото наклейки'),'explicit question missing');
check(count(payloads($saved))===2,'question must have exactly two choices');
$explicit=$send(click($saved,'/label-attach-ocr '));
check($inv->attached===['label'],'explicit OCR attachment did not work');
check(!isset($run['editor']),'used OCR URL not cleared');
$send(click($explicit,'/search-return'));
$results=$send('PC-7');
$editor=$send(click($results,'/catalog-asset '));
$send(click($editor,'/label-all '));
$photo=$send('',[['type'=>'image','payload'=>['url'=>'https://example.org/image']]]);
// Even if no field needs changing, explicitly finishing must ask about the photo.
$question=$send(click($photo,'/label-save '));
check(count($inv->saved)===1,'unchanged fields were written again');
$skipped=$send(click($question,'/label-skip-ocr '));
check(count($inv->attached)===1 && !isset($run['editor']),'skip retained photo or attached it');
check(str_contains($skipped['text'],'Фото не прикреплено'),'skip result unclear');
$send(click($skipped,'/search-return'));
$results=$send('PC-7');
$explicit=$send(click($results,'/catalog-asset '));
$photoButton=null;
foreach(payloads($explicit) as $button) { if(str_starts_with($button,'/label-photo ')&&str_ends_with($button,' equipment')){$photoButton=$button;} }
check($photoButton!==null,'missing equipment attachment');
$send($photoButton);
$confirm=$send('',[['type'=>'image','payload'=>['url'=>'https://example.org/image']]]);
$duplicate=$send(click($confirm,'/label-attach '));
check(str_contains($duplicate['text'],'Фото уже прикреплено'),'duplicate attachment not reported');
$send('/start');
$send('/edit-data');
$expiry=['editor'=>['bulk_photo'=>['url'=>'https://example.org/old','time'=>1,'kind'=>'label'],'photo'=>['url'=>'https://example.org/new','time'=>650,'kind'=>'equipment'],'values'=>['number'=>'12345']]];
LabelEditor::expirePhotos($expiry,700);
check(!isset($expiry['editor']['bulk_photo']) && isset($expiry['editor']['photo']) && $expiry['editor']['values']['number']==='12345','expiry removed fields or kept expired photo');
$photoResult=$send('',[['type'=>'image','payload'=>['url'=>'https://example.org/image']]]);
check(count(array_filter(payloads($photoResult),static fn($p)=>str_starts_with($p,'/catalog-asset ')))===1,'photo search did not deduplicate');
check(in_array(['find',null,'barcode',false],$inv->calls,true),'photo search requires inventory number');
$editor=$send(click($photoResult,'/catalog-asset '));
$back=$send(click($editor,'/label-cancel '));
$return=$send(click($back,'/catalog-return'));
check(str_contains($return['text'],'Совпадения по фото'),'return from photo results lost matches');
$screen=$send('/inventory');
check(str_contains($screen['text'],'2 из 5'),'missing progress');
$remaining=$send('/remaining 0');
check(str_contains($remaining['text'],'Не проверено: 3'),'missing remaining count');
$confirm=$send('/finish '.$uuid);
check($run['uuid']===$uuid,'finish was not confirmed');
$send(click($confirm,'/finish-confirm '));
check(!isset($run['uuid']) && isset($run['last_report']),'finish did not preserve report');
$send('/search');
$results=$send('PC-7');
$next=$send(click($results,'/catalog-page 0 7'));
check(in_array('/catalog-page 0 0',payloads($next),true),'global list missing previous page');
check(end($inv->calls)===['catalog',null,'PC-7'],'global paging lost filter');
$prompt=$send('/filter catalog');
check(in_array('/catalog-page 0 7',payloads($prompt),true),'search prompt back lost page');
$send('/search-menu');
$rooms=$send('/locations 0');
check(in_array('/locations 1',payloads($rooms),true),'rooms missing next page');
$rooms=$send('/locations 1');
check(in_array('/locations 0',payloads($rooms),true),'rooms missing previous page');
$assets=$send(click($rooms,'/catalog-room '));
$prompt=$send('/filter location');
check(in_array('/location-assets 0 0',payloads($prompt),true),'room search prompt lost parent');
$assets=$send('54321');
check(end($inv->calls)[2]==='54321','room search not scoped');
check(in_array('/locations 1',payloads($assets),true),'room assets lost parent page');
$send('/search-menu');
$types=$send('/types 0');
$assets=$send(click($types,'/type-open '));
$send('/filter type');
$assets=$send('12345');
check(end($inv->calls)[2]==='12345','type search filter lost');
check(in_array('/types 0',payloads($assets),true),'type list missing back');
$send('/search');
$results=$send('PC-7');
$next=$send('/catalog-page 0 7');
$types=$send('/types 0');
check(in_array('/catalog-page 0 7',payloads($types),true),'types must return to originating results page');
$send('/catalog-page 0 7');
$card=$send(click($next,'/catalog-asset '));
$history=$send(click($card,'/asset-history '));
$send('/filter history');
$history=$send('2026-12-10');
$next=$send(click($history,'/asset-history '.TestAsset::class.' 7 1'));
check(end($inv->calls)===['history',8,'2026-12-10'],'history paging lost filter');
check(in_array('/catalog-asset '.TestAsset::class.' 7',payloads($next),true),'history missing card back');
$send('/reports');
$report=$send('/report-list presence 0 last');
$send('/filter report');
$report=$send('PC-7');
$next=$send('/report-list presence 1 last');
check(end($inv->calls)===['report',8,'PC-7'],'report paging lost filter');
check(in_array('/check',payloads($next),true),'report missing parent');

// Narrow-screen layout: every rendered label is bounded and no long actions share a row.
$layout = Dialog::reply('Проверка', [
    [['Прикрепить фото имущества','/label-photo a equipment'],['Прикрепить фото наклейки','/label-photo a label']],
    [['Инвентарный штрихкод','/label-field a inventoryBarcode'],['Из фото (3)','/label-use-ocr a inventoryBarcode']],
    [['Предыдущая страница','/catalog-page 0 0'],['Следующая страница','/catalog-page 0 8']],
    [['Очень длинное одинаковое наименование оборудования А','/catalog-asset A 1']],
    [['Очень длинное одинаковое наименование оборудования Б','/catalog-asset A 2']],
]);
$keyboard=$layout['attachments'][0]['payload']['buttons'];
check(count($keyboard)===7,'long actions should be separated, pagination paired');
check($keyboard[0][0]['text']!==$keyboard[1][0]['text'],'photo actions indistinguishable');
check(count($keyboard[4])===2,'short pagination should share a row');
check(str_contains($layout['text'],'оборудования А') && str_contains($layout['text'],'оборудования Б'),'long names missing from message');
check($keyboard[5][0]['text']!==$keyboard[6][0]['text'],'long names need unique number');
foreach ($keyboard as $row) {
    foreach ($row as $button) { check(mb_strwidth($button['text'])<=27,'button too long'); }
    if (count($row)>1) { foreach ($row as $button) { check(mb_strwidth($button['text'])<=15,'paired button too long'); } }
}
$send('/search');
$send('PC-7');
$card=$send('/catalog-asset '.TestAsset::class.' 7');
$list=$send(click($card,'/conn '));
check(in_array('/conn-page 1',payloads($list),true),'connections not paginated');
$list=$send('/conn-page 1');
$child=$send(click($list,'/conn-open '));
check(in_array('/catalog-return',payloads($child),true),'child missing back');
$list=$send('/catalog-return');
check(str_contains($list['text'],'Страница 2'),'connection back lost page');
$send('/conn-search');
$list=$send('PC-7');
check(str_contains($list['text'],'Поиск: PC-7'),'connections search lost query');
$send('/conn-source');
$send('/edit-data');
$send('PC-7');
$editor=$send('/catalog-asset '.TestAsset::class.' 7');
$work=$send(click($editor,'/workplace '));
check(str_contains($work['text'],'Обработано: 0 из 11'),'workplace missing devices');
$editor=$send('/workplace-next');
$finished=$send(click($editor,'/label-done '));
check(isset($run['workplace_done'][TestAsset::class.':7']),'workplace completion not recorded');
$editor=$send('/workplace-next');
check($run['editor']['id']!==7,'workplace next repeated processed card');
$field=$send(click($editor,'/label-field '));
$editor=$send('new-number');
$blocked=$send(click($editor,'/conn '));
check(isset($run['editor']) && $run['editor']['values']!==$run['editor']['original'],'connection discarded dirty draft');
echo "Bot dialog scenarios passed\n";

$run=[];$send('/start');$page=$send('/division-page 0');check(in_array('/division-entity 3',payloads($page),true)&&!in_array('/division-select 3',payloads($page),true),'location shown in division menu');$stale=$send('/division-select 3');check(in_array('/division-entity 3',payloads($stale),true)&&!isset($run['division_entity']),'old location callback selected a scope');$chosen=$send('/division-entity 3');check($run['division_entity']===3&&str_contains($chosen['text'],'Школа'),'division choice');$send('/inventory');$send('/room 2');check($run['division_entity']===3,'inventory start lost scope');$send('/division-select 0');check($run['division_entity']===3,'active inventory scope changed');$send('/finish-confirm '.$run['uuid']);check($run['division_entity']===3,'inventory finish lost scope');$send('/division-select 0');check($run['division_id']===0&&!isset($run['division_entity']),'scope reset');

$run=[];$page=$send('/division-page 0');check(in_array('/division-search',payloads($page),true),'no division search');
$send('/division-search');$page=$send('сад');check(str_contains($page['text'],'Поиск: «сад»')&&in_array('/division-entity 4',payloads($page),true)&&!in_array('/division-entity 3',payloads($page),true),'division search did not filter');
$chosen=$send('/division-entity 4');check($run['division_entity']===4&&str_contains($chosen['text'],'Детский сад'),'entity selection');
$send('/inventory');$send('/room 2');check($run['division_entity']===4,'entity scope lost on start');
$send('/finish-confirm '.$run['uuid']);check($run['division_entity']===4,'entity scope lost on finish');
$send('/division-select 0');check(!isset($run['division_entity']),'entity scope not reset');
