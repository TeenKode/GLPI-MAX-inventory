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
    // A small label in a larger equipment photo, with synthetic EAN-13 bars.
    $fixture=imagecreatetruecolor(1600,1200);
    $bg=imagecolorallocate($fixture,140,140,140);
    $paper=imagecolorallocate($fixture,240,240,240);
    $ink=imagecolorallocate($fixture,14,14,14);
    imagefill($fixture,0,0,$bg);
    imagefilledrectangle($fixture,770,460,1460,890,$paper);
    imagettftext($fixture,21,0,795,505,$ink,$font,'Ноутбук для персонала');
    imagettftext($fixture,20,0,890,548,$ink,$font,'Код 00-777777');
    imagettftext($fixture,23,0,915,595,$ink,$font,'Инв. № 00123456');
    $left=['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011'];
    $right=array_map(static fn($s)=>strtr($s,'01','10'),$left);
    $parity='LGGLLG';$code='5901234123457';$bits='101';
    for($i=1;$i<=6;$i++){
        $s=$left[(int)$code[$i]];
        $bits.=$parity[$i-1]==='L'?$s:strrev(strtr($s,'01','10'));
    }
    $bits.='01010';
    for($i=7;$i<=12;$i++){$bits.=$right[(int)$code[$i]];}
    $bits.='101';
    foreach(str_split($bits) as $i=>$bit){if($bit==='1'){imagefilledrectangle($fixture,830+$i*6,630,835+$i*6,815,$ink);}}
    imagettftext($fixture,20,0,970,850,$ink,$font,$code);
    foreach(['normal','dark','shadow','rotated-shadow'] as $condition){
        $im=imagerotate($fixture,$condition==='rotated-shadow'?180:0,0xffffff);
        if($condition==='dark'){imagefilter($im,IMG_FILTER_BRIGHTNESS,-100);}
        if(str_contains($condition,'shadow')){
            // Broad uneven shadow, preserving the dark strokes.
            for($x=0;$x<imagesx($im);$x+=8){
                $alpha=(int)(75+47*$x/imagesx($im));
                $shade=imagecolorallocatealpha($im,0,0,0,$alpha);
                imagefilledrectangle($im,$x,0,min($x+7,imagesx($im)-1),imagesy($im)-1,$shade);
            }
        }
        ob_start();imagejpeg($im,null,90);$bytes=ob_get_clean();
        $start=microtime(true);
        $result=Labels::inspect($bytes,$dir,true);
        printf("Fast mode %s: %.2fs\n",$condition,microtime(true)-$start);
        if($condition==='normal'){
            $start=microtime(true);$baseline=Labels::inspect($bytes,$dir);
            printf("Exhaustive mode %s: %.2fs\n",$condition,microtime(true)-$start);
            check(in_array('00123456',$baseline['labelled_numbers'],true),'baseline lost number');
        }
        check(in_array('00123456',$result['labelled_numbers'],true),'lighting '.$condition.': '.json_encode($result,JSON_UNESCAPED_UNICODE));
        check(in_array('Ноутбук для персонала',$result['names'],true),'lighting name '.$condition.': '.json_encode($result,JSON_UNESCAPED_UNICODE));
        check(count(glob($dir.'/*'))===0,'lighting OCR left temporary photos');
        echo "Lighting $condition: passed\n";
        unset($im,$bytes);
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
