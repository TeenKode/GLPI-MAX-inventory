<?php
use GlpiPlugin\Maxinventory\PhotoProgress;
use GlpiPlugin\Maxinventory\PhotoCancelled;
require __DIR__.'/../mobilescan/src/PhotoProgress.php';
function check(bool $ok,string $msg):void{if(!$ok){throw new RuntimeException($msg);}}
$u=['update_type'=>'message_callback','message'=>['recipient'=>['chat_type'=>'dialog']],
    'callback'=>['user'=>['user_id'=>42],'callback_id'=>'a','payload'=>'/ocr-cancel x']];
check(PhotoProgress::isCancel($u,'42','/ocr-cancel x'),'own cancellation');
check(!PhotoProgress::isCancel($u,'43','/ocr-cancel x'),'foreign cancellation');
check(!PhotoProgress::isCancel($u,'42','/ocr-cancel y'),'stale cancellation');
$out=[];$status=-1;
PhotoProgress::execute(['/usr/bin/timeout','-k','1','5','/bin/echo','hello'],$out,$status,'test');
check($status===0 && $out===['hello'],'process output and status');
$start=microtime(true);$calls=0;$cancelled=false;
PhotoProgress::set(static function()use(&$calls):void{if(++$calls>=3){throw new PhotoCancelled();}});
try{PhotoProgress::execute(['/usr/bin/timeout','-k','1','30','/bin/sleep','25'],$out,$status,'test');}
catch(PhotoCancelled){$cancelled=true;}
finally{PhotoProgress::set(null);}
check($cancelled && microtime(true)-$start<3,'child cancellation must not wait for timeout');
echo "Photo progress and process cancellation tests passed\n";
