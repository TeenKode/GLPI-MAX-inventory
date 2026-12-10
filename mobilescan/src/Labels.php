<?php

namespace GlpiPlugin\Maxinventory;

require_once __DIR__.'/PhotoProgress.php';

final class Labels
{
    private const MIN_ANCHOR_CONFIDENCE = 55.0;
    private const MAX_PIXELS = 3_000_000;

    public static function read(string $bytes, string $directory): array
    {
        $result = self::inspect($bytes, $directory);
        return self::values(array_merge($result['barcodes'], $result['numbers']));
    }

    public static function inspect(string $bytes, string $directory, bool $fast=false): array
    {
        $free = disk_free_space($directory);
        if ($free === false || $free < 16 * 1024 * 1024) {
            throw new \DomainException('Сейчас серверу не хватает места для распознавания фото. Введите значение вручную.');
        }
        $path = tempnam($directory, 'photo-');
        if ($path === false) {
            throw new \RuntimeException('Cannot allocate temporary photo');
        }
        try {
            PhotoProgress::tick('Подготовка фотографии');
            $size = @getimagesizefromstring($bytes);
            if (!$size || $size[0]*$size[1]>12_000_000 || strlen($bytes)>8_000_000) {
                throw new \DomainException('Пришлите фото размером до 12 Мп и 8 МБ.');
            }
            $image = @imagecreatefromstring($bytes);
            if (!$image) {
                throw new \DomainException('Не удалось декодировать изображение.');
            }
            if ($size[0]*$size[1]>self::MAX_PIXELS) {
                $scale=sqrt(self::MAX_PIXELS/($size[0]*$size[1]));
                $smaller=imagescale($image,max(1,(int)floor($size[0]*$scale)),max(1,(int)floor($size[1]*$scale)),IMG_BILINEAR_FIXED);
                if (!$smaller) { throw new \RuntimeException('Cannot resize OCR image'); }
                $image=$smaller;
                unset($smaller);
            }
            unset($bytes);
            if (!imagejpeg($image,$path,95)) { throw new \RuntimeException('Cannot stage OCR image'); }
            $barcodes=[];$barcodeStatus=-1;
            PhotoProgress::execute(['/usr/bin/timeout','-k','1','5','/usr/bin/zbarimg','--quiet','--raw',$path],$barcodes,$barcodeStatus,'Поиск штрихкода');
            if (!in_array($barcodeStatus,[0,4],true)) { error_log('GLPI OCR: ZBar exit '.$barcodeStatus); }
            $codes=self::values($barcodeStatus===0?$barcodes:[]);
            $passes=[];
            // Every cardinal rotation gets its own bounded attempt. No cropping or
            // low-confidence match is allowed to consume the rotation budget first.
            $focusedDone=false;
            foreach ([0,90,180,270] as $angle) {
                $passes[]=self::pass($image,$path,$angle,11,5);
                if($fast && self::complete($passes,$codes)){break;}
                if($fast && $angle===0 && count($codes)===1){
                    // On wide equipment photos a barcode is often already
                    // decoded, but the inventory number is tiny. Try the
                    // focused label before three more whole-image rotations.
                    $passes=array_merge($passes,self::focusedPasses($image,$path,$codes));
                    $focusedDone=true;
                    if(self::complete($passes,$codes)){break;}
                }
            }
            // Locate the parallel bars geometrically; ZBar remains the only
            // source of decoded barcode values. The geometry also works when
            // the bars are visible but their checksum cannot be decoded.
            if(!$focusedDone&&(!$fast||!self::complete($passes,$codes))){
                $focused=self::focusedPasses($image,$path,$fast?$codes:[]);
                $passes=array_merge($passes,$focused);
            }
            $best=self::best($passes);
            // Sparse text is appropriate for a whole label in a photograph.
            // A block pass on the best orientation often recovers a missing name.
            if(!$fast||!self::complete($passes,$codes)){
                $passes[]=self::pass($image,$path,$best['angle']??0,6,5,true,2);
            }
            $best=self::best($passes);
            if (!$best || !$best['strong'] || !$best['names']) {
                $passes[]=self::pass($image,$path,$best['angle']??0,11,5,true,1);
                $best=self::best($passes);
            }
            if (!$best || !$best['strong'] || !$best['names']) {
                // Oblique labels: diagonal rotations and a small skew correction.
                // Independent per-pass limits keep a bad orientation from starving
                // the remaining ones; skip optional work after a strong candidate.
                $seed=$best['angle']??0;
                foreach ([($seed+15)%360,($seed+345)%360,45,135,225,315] as $angle) {
                    $passes[]=self::pass($image,$path,$angle,11,3,true,2);
                    $best=self::best($passes);
                    if ($best && $best['strong'] && $best['names']) { break; }
                }
            }
            $best=self::best($passes);
            if ($best===null) {
                // A successful empty TSV means unreadable text; all failed subprocesses
                // mean an engine problem. A decoded barcode remains useful either way.
                if (!$codes) { throw new \DomainException('Распознавание текста временно недоступно. Введите номер вручную.'); }
                return ['barcodes'=>$codes,'labelled_numbers'=>[],'numbers'=>[],'text'=>'','names'=>[]];
            }
            $labelled=$numbers=$names=$lines=[];
            // Retain distinct credible anchors from every rotation: ambiguous
            // identifiers must remain ambiguous, rather than silently choosing one.
            foreach ($passes as $pass) {
                if ($pass===null) { continue; }
                $labelled=array_merge($labelled,$pass['strong']);
            }
            // Other candidates and names come from the best orientation, including
            // its alternate segmentation pass; do not fill menus with upside-down noise.
            $same=array_values(array_filter($passes,static fn($p)=>$p!==null&&$p['angle']===$best['angle']));
            usort($same,static fn($a,$b)=>$b['score']<=>$a['score']);
            foreach ($same as $pass) {
                $numbers=array_merge($numbers,$pass['numbers']);
                $names=array_merge($names,$pass['names']);
                $lines=array_merge($lines,$pass['lines']);
            }
            $labelled=self::values(array_merge($best['strong'],$labelled));
            return [
                'barcodes'=>$codes,
                'labelled_numbers'=>$labelled,
                'numbers'=>self::values(array_merge($labelled,$numbers)),
                'names'=>self::values($names),
                'text'=>implode("\n",self::values($lines,60)),
                'rotation'=>$best['angle'],
            ];
        } finally {
            if (is_file($path)) { unlink($path); }
        }
    }

    // Early exit only in manual full-label editing, with all three fields
    // available and one unambiguous high-confidence inventory anchor.
    // Automatic inventory verification always keeps exhaustive passes.
    private static function complete(array $passes,array $codes): bool
    {
        if(count($codes)!==1){return false;}
        $anchors=[];
        foreach($passes as $p){if($p!==null){$anchors=array_merge($anchors,$p['strong']);}}
        $best=self::best($passes);
        return count(array_unique($anchors))===1 && $best!==null && count($best['strong'])===1 && !empty($best['names']);
    }

    private static function pass(\GdImage $image,string $path,int $angle,int $psm,int $seconds,bool $contrast=false,int $threshold=0): ?array
    {
        PhotoProgress::tick($contrast?'Коррекция освещения':'Проверка ориентации');
        // Copy before filtering so the next pass always starts from the original.
        $variant=($angle!==0 || $contrast) ? imagerotate($image,$angle,0xffffff) : $image;
        if (!$variant) { return null; }
        if ($contrast) {
            self::normalize($variant);
        }
        if (!imagejpeg($variant,$path,95)) { throw new \RuntimeException('Cannot stage OCR variant'); }
        unset($variant);
        $out=[];$status=-1;
        PhotoProgress::execute(['/usr/bin/env','OMP_THREAD_LIMIT=1','/usr/bin/timeout','-k','1',(string)$seconds,
            '/usr/bin/tesseract',$path,'stdout','-l','rus+eng','--oem','1','--psm',(string)$psm,
            '-c','thresholding_method='.$threshold,'tsv'],$out,$status,'Распознавание текста');
        if ($status!==0) {
            error_log('GLPI OCR: Tesseract exit '.$status.' rotation='.$angle.' psm='.$psm);
            return null;
        }
        $rows=self::parseTsv($out);
        return self::analyse($rows)+['angle'=>$angle];
    }

    // Estimate robust luminance percentiles on a bounded sample. Stretch only
    // the usable range, then lighten dark frames. Sauvola/Adaptive Otsu handle
    // remaining local differences in illumination without inventing characters.
    private static function normalize(\GdImage $image): void
    {
        imagefilter($image,IMG_FILTER_GRAYSCALE);
        $w=imagesx($image);$h=imagesy($image);$hist=array_fill(0,256,0);
        $step=max(1,(int)sqrt($w*$h/12000));$n=0;
        for($y=0;$y<$h;$y+=$step) {
            for($x=0;$x<$w;$x+=$step) {
                $hist[imagecolorat($image,$x,$y)&255]++;$n++;
            }
        }
        $sum=0;$lo=0;$hi=255;
        foreach($hist as $v=>$count){$sum+=$count;if($sum>=$n*.03){$lo=$v;break;}}
        $sum=0;
        for($v=255;$v>=0;$v--){$sum+=$hist[$v];if($sum>=$n*.03){$hi=$v;break;}}
        if($hi<150) { imagegammacorrect($image,1.0,1.7); }
        if($hi-$lo<150 && $hi-$lo>=20) { imagefilter($image,IMG_FILTER_CONTRAST,-22); }
    }

    // Find barcode-like runs of alternating edges in horizontal scanlines.
    // Track consistent spans over adjacent rows; short text lines cannot
    // ordinarily satisfy the vertical persistence constraint.
    private static function barRegions(\GdImage $image): array
    {
        $w=imagesx($image);$h=imagesy($image);
        $step=max(2,(int)ceil($h/480));$gap=max(9,(int)ceil($w/45));
        $tracks=[];$done=[];
        for($y=0;$y<$h;$y+=$step) {
            if($y%($step*24)===0){PhotoProgress::tick('Поиск области наклейки');}
            $runs=[];$first=-1;$last=-1;$count=0;
            $prev=(imagecolorat($image,0,$y)>>8)&255;
            for($x=1;$x<$w;$x++){
                $v=(imagecolorat($image,$x,$y)>>8)&255;
                if(abs($v-$prev)>=18){
                    if($last>=0 && $x-$last>$gap){
                        if($count>=27&&$last-$first>=45&&$count>=($last-$first)*.10){$runs[]=[$first,$last,$count];}
                        $first=-1;$count=0;
                    }
                    if($first<0){$first=$x;}
                    $last=$x;$count++;
                }
                $prev=$v;
            }
            if($first>=0&&$count>=27&&$last-$first>=45&&$count>=($last-$first)*.10){$runs[]=[$first,$last,$count];}
            foreach($tracks as $k=>$t){
                if($y-$t['last']>$step*2){$done[]=$t;unset($tracks[$k]);}
            }
            foreach(array_slice($runs,0,24) as [$left,$right,$edges]){
                $found=false;
                foreach($tracks as $k=>$t){
                    $overlap=min($right,$t['right'])-max($left,$t['left']);
                    $span=max($right-$left,$t['right']-$t['left']);
                    if($overlap<$span*.65||$t['last']===$y){continue;}
                    $tracks[$k]['left']=min($left,$t['left']);
                    $tracks[$k]['right']=max($right,$t['right']);
                    $tracks[$k]['last']=$y;$tracks[$k]['rows']++;
                    $tracks[$k]['edges']+=$edges;$found=true;break;
                }
                if(!$found&&count($tracks)<48){$tracks[]=['left'=>$left,'right'=>$right,'top'=>$y,'last'=>$y,'rows'=>1,'edges'=>$edges];}
            }
        }
        $done=array_merge($done,array_values($tracks));$regions=[];
        foreach($done as $t){
            $width=$t['right']-$t['left'];$height=$t['last']-$t['top']+$step;
            if($t['rows']<5||$height<$width*.10||$height>$width*.95||$width>$w*.98){continue;}
            $t['rank']=$t['rows']*min(150,$t['edges']/$t['rows']);
            $regions[]=$t;
        }
        usort($regions,static fn($a,$b)=>$b['rank']<=>$a['rank']);
        return array_slice($regions,0,2);
    }

    private static function focusedPasses(\GdImage $image,string $path,array $codes=[]): array
    {
        $passes=[];$regions=[];
        // Only two orthogonal axes are needed to locate bars; OCR checks the
        // text on both sides to distinguish upright from upside down.
        foreach([0,90] as $angle){
            $frame=$angle===0?$image:imagerotate($image,$angle,0xffffff);
            if(!$frame){continue;}
            foreach(self::barRegions($frame) as $bar){$regions[]=$bar+['angle'=>$angle];}
            unset($frame);
        }
        usort($regions,static fn($a,$b)=>$b['rank']<=>$a['rank']);
        foreach(array_slice($regions,0,2) as $bar){
            $angle=$bar['angle'];
            $frame=$angle===0?$image:imagerotate($image,$angle,0xffffff);
            if(!$frame){continue;}
            $w=imagesx($frame);$h=imagesy($frame);$span=$bar['right']-$bar['left'];
            $x=max(0,(int)floor($bar['left']-.30*$span));
            $right=min($w,(int)ceil($bar['right']+.30*$span));
            foreach([false,true] as $reverse){
                $y=$reverse?max(0,(int)floor($bar['last']-.015*$span)):max(0,(int)floor($bar['top']-.48*$span));
                $bottom=$reverse?min($h,(int)ceil($bar['last']+.48*$span)):min($h,(int)ceil($bar['top']+.015*$span));
                if($bottom-$y<15||$right-$x<45){continue;}
                $crop=imagecrop($frame,['x'=>$x,'y'=>$y,'width'=>$right-$x,'height'=>$bottom-$y]);
                if(!$crop){continue;}
                $scale=min(3,1800/imagesx($crop),sqrt(1500000/(imagesx($crop)*imagesy($crop))));
                if($scale>1.05){
                    $scaled=imagescale($crop,(int)(imagesx($crop)*$scale),(int)(imagesy($crop)*$scale),IMG_BICUBIC_FIXED);
                    if($scaled){$crop=$scaled;unset($scaled);}
                }
                $p=self::pass($crop,$path,$reverse?180:0,6,4,true,2);
                if($p!==null){
                    $p['angle']=($angle+($reverse?180:0))%360;
                    if($p['strong']&&$p['names']){$p['score']+=120;}
                    $passes[]=$p;
                }
                // A second threshold is useful when local Sauvola loses thin
                // strokes. Never repeat indefinitely.
                if($p===null||!$p['strong']||!$p['names']){
                    $p=self::pass($crop,$path,$reverse?180:0,11,3,true,1);
                    if($p!==null){
                        $p['angle']=($angle+($reverse?180:0))%360;
                        if($p['strong']&&$p['names']){$p['score']+=120;}
                        $passes[]=$p;
                    }
                }
                unset($crop);
                if(self::complete($passes,$codes)){return $passes;}
            }
            unset($frame);
        }
        return $passes;
    }

    // Tesseract TSV word rows carry bounding boxes and individual confidence.
    private static function parseTsv(array $out): array
    {
        $groups=[];
        foreach ($out as $row) {
            $v=explode("\t",$row,12);
            if (count($v)!==12 || $v[0]!=='5' || !is_numeric($v[10])) { continue; }
            $word=trim($v[11]);
            if ($word==='' || !mb_check_encoding($word,'UTF-8') || preg_match('/[\x00-\x1f\x7f]/u',$word)) { continue; }
            $key=implode(':',array_slice($v,1,4));
            $groups[$key]['words'][]=$word;
            $groups[$key]['confidence'][]=max(0,min(100,(float)$v[10]));
        }
        $lines=[];
        foreach ($groups as $group) {
            $line=implode(' ',$group['words']);
            if (mb_strlen($line)>255) { continue; }
            $lines[]=['text'=>$line,'confidence'=>array_sum($group['confidence'])/count($group['confidence'])];
        }
        return array_slice($lines,0,300);
    }

    // Do not guess lookalike characters or strip leading zeros. A token must
    // contain a digit; optional prefixes and suffixes may be Latin or Cyrillic.
    private static function token(string $value): ?string
    {
        $value=trim(str_replace(["\u{2010}","\u{2011}","\u{2013}","\u{2212}"],'-',$value));
        if (preg_match('/\A\d+(?:\h+\d+)+\z/u',$value)) { $value=preg_replace('/\h/u','',$value); }
        if (mb_strlen($value)<2 || mb_strlen($value)>50 || !preg_match('/\d/u',$value)
            || !preg_match('/\A[\pL\d]+(?:[-._\/][\pL\d]+)*\z/u',$value)) { return null; }
        return $value;
    }

    private static function analyse(array $rows): array
    {
        $strong=[];$numbers=[];$names=[];$lines=[];$anchor=-1;$quality=0.0;$letters=0;
        $marker='/\A\s*(?:и[нм]в(?:ентарный)?\.?|inv(?:entory)?\.?)(?:\h*(?:номер|number|no\.?))?\h*[:№#]?\h*(.*)\z/iu';
        foreach ($rows as $index=>$row) {
            $line=$row['text'];$confidence=$row['confidence'];
            $lines[]=$line;
            $quality+=$confidence;
            $letters+=min(40,preg_match_all('/[\pL\d]/u',$line));
            if (preg_match($marker,$line,$m)) {
                $value=self::token($m[1]);
                if ($value===null && trim($m[1])==='' && isset($rows[$index+1])) {
                    $value=self::token($rows[$index+1]['text']);
                    $confidence=min($confidence,$rows[$index+1]['confidence']);
                }
                if ($value!==null) {
                    $numbers[]=$value;
                    if ($confidence>=self::MIN_ANCHOR_CONFIDENCE) { $strong[]=$value; }
                    if ($anchor<0) { $anchor=$index; }
                }
                continue;
            }
            // Unanchored tokens are only manual suggestions, never "labelled".
            if (preg_match('/\A(?:код|code|s\/?n|serial|серийн\pL*)\b/iu',$line)) { continue; }
            if (($value=self::token($line))!==null) { $numbers[]=$value; }
        }
        $candidates=[];
        foreach ($rows as $index=>$row) {
            $line=$row['text'];
            if ($row['confidence']<30 || !preg_match('/\pL{3}/u',$line)
                || preg_match($marker,$line)
                || preg_match('/\A\s*(?:код|code|штрихкод|barcode|серийн\pL*|serial|s\/?n|№)\b/iu',$line)) { continue; }
            $rank=$row['confidence']+($anchor>=0&&$index<$anchor?max(0,30-5*($anchor-$index)):0);
            $candidates[]=['text'=>$line,'rank'=>$rank];
        }
        usort($candidates,static fn($a,$b)=>$b['rank']<=>$a['rank']);
        $names=array_column($candidates,'text');
        $strong=self::values($strong);
        $score=($strong?1000:0)+($anchor>=0?200:0)+($names?100:0)
            +($rows?$quality/count($rows):0)+min(100,$letters);
        return ['strong'=>$strong,'numbers'=>self::values(array_merge($strong,$numbers)),
            'names'=>self::values($names),'lines'=>$lines,'score'=>$score];
    }

    private static function best(array $passes): ?array
    {
        $best=null;
        foreach ($passes as $pass) {
            if ($pass!==null && ($best===null || $pass['score']>$best['score'])) { $best=$pass; }
        }
        return $best;
    }

    private static function values(array $lines,int $limit=10): array
    {
        $lines=array_filter(array_map('trim',$lines),static fn(string $line):bool=>
            $line!=='' && mb_check_encoding($line,'UTF-8') && mb_strlen($line)<=255
            && !preg_match('/[\x00-\x1f\x7f]/u',$line));
        return array_slice(array_values(array_unique($lines)),0,$limit);
    }
}
