<?php
require __DIR__.'/../mobilescan/src/Labels.php';
use GlpiPlugin\Maxinventory\Labels;

function check(bool $ok,string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
$dir=sys_get_temp_dir().'/inventory-ocr-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
$font='/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
check(is_readable($font),'missing fixture font');
try {
    $label=imagecreatetruecolor(950,360);
    $white=imagecolorallocate($label,255,255,255);
    $black=imagecolorallocate($label,0,0,0);
    imagefill($label,0,0,$white);
    imagettftext($label,34,0,45,100,$black,$font,'Компьютер учителя');
    imagettftext($label,30,0,45,190,$black,$font,'Инв. № 00123456');
    imagettftext($label,24,0,45,265,$black,$font,'Код ГУ 777777');
    foreach ([0,90,180,270,45] as $angle) {
        $variant=imagerotate($label,$angle,$white);
        ob_start();imagejpeg($variant,null,94);$bytes=ob_get_clean();
        $start=microtime(true);
        $result=Labels::inspect($bytes,$dir);
        check(in_array('00123456',$result['labelled_numbers'],true),'missing exact inventory number at '.$angle.': '.json_encode($result,JSON_UNESCAPED_UNICODE));
        check(!in_array('777777',$result['labelled_numbers'],true),'institution code treated as inventory number');
        check(in_array('Компьютер учителя',$result['names'],true),'missing name at '.$angle.': '.json_encode($result,JSON_UNESCAPED_UNICODE));
        check(count(glob($dir.'/*'))===0,'OCR left temporary photos');
        printf("Angle %d: %.2fs, correction %d\n",$angle,microtime(true)-$start,$result['rotation']);
        unset($variant,$bytes);
    }
    // Parser-level check of mixed-script identifiers independently of font OCR.
    $method=new ReflectionMethod(Labels::class,'analyse');
    $r=$method->invoke(null,[
        ['text'=>'МФУ Pantum','confidence'=>95],
        ['text'=>'Инв. № 3Б001145','confidence'=>90],
        ['text'=>'Код ГУ 777777','confidence'=>95],
        ['text'=>'Инв. № 111111','confidence'=>20],
    ]);
    check($r['strong']===['3Б001145'],'mixed identifier or confidence gate broken');
    check(in_array('111111',$r['numbers'],true),'low confidence candidate must remain manually selectable');
    echo "Real Tesseract orientation and parser tests passed\n";
} finally {
    foreach (glob($dir.'/*')?:[] as $f) { unlink($f); }
    rmdir($dir);
}
