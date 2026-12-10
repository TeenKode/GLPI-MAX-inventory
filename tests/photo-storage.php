<?php
// Exercise the real shared photo handler with a fake GLPI DB and Document.
define('READ',1); define('UPDATE',2); define('CREATE',4);
$dir=sys_get_temp_dir().'/glpi-photo-test-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
define('GLPI_DOC_DIR',$dir); define('GLPI_TMP_DIR',$dir);
final class Session {
    public static int $user=7;
    public static function getLoginUserID(): int { return self::$user; }
    public static function haveAccessToEntity($id,$recursive): bool { return true; }
}
final class Computer {
    public array $fields=['name'=>'Test computer','entities_id'=>1];
    public function getFromDB($id): bool { return true; }
    public function can($id,$right): bool { return true; }
}
final class Document {
    public static array $docs=[];
    public static array $links=[];
    public array $fields=[];
    public function getFromDB($id): bool {
        if (!isset(self::$docs[$id])) { return false; }
        $this->fields=self::$docs[$id]; return true;
    }
    public function can($id,$right,$values=[]): bool { return true; }
    public function add($values): int {
        $id=count(self::$docs)+1;
        self::$docs[$id]=['is_deleted'=>0];
        self::$links[$id]=[$values['itemtype'],$values['items_id']];
        return $id;
    }
}
function countElementsInTable($table,$where): int {
    return (int)((Document::$links[$where['documents_id']]??null)===[$where['itemtype'],$where['items_id']]);
}
final class TestDB {
    public array $photos=[];
    public bool $locked=false;
    public bool $transaction=false;
    public function doQuery($sql): array {
        if(str_contains($sql,'GET_LOCK')) { $this->locked=true; }
        if(str_contains($sql,'RELEASE_LOCK')) { $this->locked=false; }
        return ['acquired'=>1];
    }
    public function fetchAssoc($result): array { return $result; }
    public function beginTransaction(): void { $this->transaction=true; }
    public function commit(): void { $this->transaction=false; }
    public function rollBack(): void { $this->transaction=false; }
    public function request($q): array {
        if($q['FROM']==='glpi_assets_assetdefinitions') { return []; }
        if($q['FROM']!=='glpi_plugin_mobilescan_photos') { throw new RuntimeException('Unexpected query'); }
        return array_values(array_filter($this->photos,static function($row)use($q){
            foreach($q['WHERE'] as $k=>$v){if($row[$k]!==$v){return false;}} return true;
        }));
    }
    public function insert($table,$row): bool {
        if(!$this->locked||!$this->transaction){throw new RuntimeException('Unserialized insert');}
        $this->photos[]=$row; return true;
    }
}
function check(bool $ok,string $message): void { if(!$ok){throw new RuntimeException($message);} }
require __DIR__.'/../mobilescan/inc/photos.php';
$DB=new TestDB();
$file=$dir.'/sample.jpg';
try {
    $image=imagecreatetruecolor(32,32);
    imagejpeg($image,$file,85);
    $input=['user'=>7,'type'=>'Computer','id'=>90,'uuid'=>'00000000-0000-0000-0000-000000000001','kind'=>'label'];
    $first=plugin_mobilescan_photo($input,$file);
    check(empty($first['already'])&&count(Document::$docs)===1,'first photo was not saved');
    $again=plugin_mobilescan_photo($input,$file);
    check(!empty($again['already'])&&$again['documentId']===$first['documentId'],'same UUID not idempotent');
    Session::$user=8;
    $input['user']=8;$input['kind']='equipment';$input['uuid']='00000000-0000-0000-0000-000000000002';
    $duplicate=plugin_mobilescan_photo($input,$file);
    check(!empty($duplicate['already'])&&$duplicate['documentId']===$first['documentId'],'same image with different category/user created duplicate');
    check(count(Document::$docs)===1&&count(Document::$links)===1,'duplicate document or link exists');
    $replay=plugin_mobilescan_photo($input,$file);
    check(!empty($replay['already'])&&count($DB->photos)===2,'duplicate receipt is not idempotent');
    $input['id']=91;$input['uuid']='00000000-0000-0000-0000-000000000003';
    $other=plugin_mobilescan_photo($input,$file);
    check($other['documentId']!==$first['documentId'],'different asset incorrectly deduplicated');
    unset(Document::$links[$first['documentId']]);
    $input['id']=90;$input['uuid']='00000000-0000-0000-0000-000000000004';
    $restored=plugin_mobilescan_photo($input,$file);
    check(empty($restored['already'])&&$restored['documentId']!==$first['documentId'],'detached photo not replaceable');
    check(!$DB->locked&&!$DB->transaction,'lock or transaction leaked');
    check(count(glob($dir.'/*'))===1,'temporary upload files leaked');
    echo "Shared photo deduplication tests passed\n";
} finally {
    foreach(glob($dir.'/*')?:[] as $f){unlink($f);}rmdir($dir);
}
