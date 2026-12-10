<?php

namespace GlpiPlugin\Maxinventory;

final class Labels
{
    private const MIN_ANCHOR_CONFIDENCE = 55.0;
    private const MAX_PIXELS = 3_000_000;

    public static function read(string $bytes, string $directory): array
    {
        $result = self::inspect($bytes, $directory);
        return self::values(array_merge($result['barcodes'], $result['numbers']));
    }

    public static function inspect(string $bytes, string $directory): array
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
            $barcodes=[];
            exec('/usr/bin/timeout -k 1 5 /usr/bin/zbarimg --quiet --raw '.escapeshellarg($path).' 2>/dev/null',$barcodes,$barcodeStatus);
            if (!in_array($barcodeStatus,[0,4],true)) { error_log('GLPI OCR: ZBar exit '.$barcodeStatus); }
            $codes=self::values($barcodeStatus===0?$barcodes:[]);
            $passes=[];
            // Every cardinal rotation gets its own bounded attempt. No cropping or
            // low-confidence match is allowed to consume the rotation budget first.
            foreach ([0,90,180,270] as $angle) {
                $passes[]=self::pass($image,$path,$angle,11,5);
            }
            $best=self::best($passes);
            // Sparse text is appropriate for a whole label in a photograph.
            // A block pass on the best orientation often recovers a missing name.
            $passes[]=self::pass($image,$path,$best['angle']??0,6,5,true);
            $best=self::best($passes);
            if (!$best || !$best['strong']) {
                // Oblique labels: diagonal rotations and a small skew correction.
                // Independent per-pass limits keep a bad orientation from starving
                // the remaining ones; skip optional work after a strong candidate.
                $seed=$best['angle']??0;
                foreach ([($seed+15)%360,($seed+345)%360,45,135,225,315] as $angle) {
                    $passes[]=self::pass($image,$path,$angle,11,3,true);
                    $best=self::best($passes);
                    if ($best && $best['strong']) { break; }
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

    private static function pass(\GdImage $image,string $path,int $angle,int $psm,int $seconds,bool $contrast=false): ?array
    {
        // Copy before filtering so the next pass always starts from the original.
        $variant=($angle!==0 || $contrast) ? imagerotate($image,$angle,0xffffff) : $image;
        if (!$variant) { return null; }
        if ($contrast) {
            imagefilter($variant,IMG_FILTER_GRAYSCALE);
            imagefilter($variant,IMG_FILTER_CONTRAST,-20);
        }
        if (!imagejpeg($variant,$path,95)) { throw new \RuntimeException('Cannot stage OCR variant'); }
        unset($variant);
        $out=[];
        exec('OMP_THREAD_LIMIT=1 /usr/bin/timeout -k 1 '.$seconds.' /usr/bin/tesseract '.escapeshellarg($path)
            .' stdout -l rus+eng --oem 1 --psm '.$psm.' tsv 2>/dev/null',$out,$status);
        if ($status!==0) {
            error_log('GLPI OCR: Tesseract exit '.$status.' rotation='.$angle.' psm='.$psm);
            return null;
        }
        $rows=self::parseTsv($out);
        return self::analyse($rows)+['angle'=>$angle];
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
