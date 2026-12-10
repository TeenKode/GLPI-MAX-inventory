<?php

namespace GlpiPlugin\Maxinventory;

final class Labels
{
    public static function read(string $bytes, string $directory): array
    {
        $result = self::inspect($bytes, $directory);
        return array_slice(array_values(array_unique(array_merge($result['barcodes'], $result['numbers']))), 0, 10);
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
            if (!$size) {
                throw new \DomainException('Не удалось прочитать изображение.');
            }
            $pixels = $size[0] * $size[1];
            if ($pixels > 3_000_000) {
                $image = @imagecreatefromstring($bytes);
                if (!$image) {
                    throw new \DomainException('Не удалось декодировать изображение.');
                }
                $scale = sqrt(3_000_000 / $pixels);
                $width = max(1, (int) floor($size[0] * $scale));
                $height = max(1, (int) floor($size[1] * $scale));
                $smaller = imagecreatetruecolor($width, $height);
                imagefill($smaller, 0, 0, imagecolorallocate($smaller, 255, 255, 255));
                imagecopyresampled($smaller, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
                unset($image, $bytes);
                if (!imagejpeg($smaller, $path, 90)) {
                    throw new \RuntimeException('Cannot save normalized photo');
                }
                unset($smaller);
            } elseif (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Cannot save temporary photo');
            }
            $file = escapeshellarg($path);
            $barcodes = [];
            exec('/usr/bin/timeout 10 /usr/bin/zbarimg --quiet --raw ' . $file . ' 2>/dev/null', $barcodes);
            $codes = self::values($barcodes);
            $deadline = microtime(true) + 18;
            $lines = self::ocr($path, $deadline);
            [$labelled, $structured, $loose] = self::numbers($lines);
            if (!$labelled) {
                $image = @imagecreatefromstring(file_get_contents($path));
                if ($image) {
                    // Try the usual position of text on a centred equipment label before scanning noisy surroundings.
                    $w = imagesx($image);
                    $h = imagesy($image);
                    foreach ([[.2, .385, .63, .09], [.23, .40, .34, .06]] as [$x, $y, $width, $height]) {
                        $region = imagecrop($image, ['x' => (int) ($w * $x), 'y' => (int) ($h * $y),
                            'width' => max(1, (int) ($w * $width)), 'height' => max(1, (int) ($h * $height))]);
                        if (!$region) {
                            continue;
                        }
                        $enlarged = imagescale($region, min(1800, imagesx($region) * 2));
                        if ($enlarged && imagejpeg($enlarged, $path, 95)) {
                            $focused = self::ocr($path, $deadline, 6);
                            [$labelled, $focusedStructured, $focusedLoose] = self::numbers($focused);
                            $structured = array_merge($focusedStructured, $structured);
                            $loose = array_merge($focusedLoose, $loose);
                            if ($labelled) {
                                $lines = array_merge($focused, $lines);
                            }
                        }
                        unset($region, $enlarged);
                        if ($labelled) {
                            break;
                        }
                    }
                    imagefilter($image, IMG_FILTER_GRAYSCALE);
                    imagefilter($image, IMG_FILTER_CONTRAST, -35);
                    foreach ([0, 90, 270, 180] as $angle) {
                        if ($labelled || microtime(true) >= $deadline) {
                            break;
                        }
                        $variant = $angle === 0 ? $image : imagerotate($image, $angle, 0xffffff);
                        if (!$variant || !imagejpeg($variant, $path, 95)) {
                            continue;
                        }
                        unset($variant);
                        $variantLines = self::ocr($path, $deadline);
                        [$preferred, $variantStructured, $other] = self::numbers($variantLines);
                        $structured = array_merge($structured, $variantStructured);
                        $loose = array_merge($loose, $other);
                        if ($preferred) {
                            $labelled = $preferred;
                            $lines = array_merge($variantLines, $lines);
                            break;
                        }
                        $lines = array_merge($lines, $variantLines);
                    }
                }
            }
            $text = implode("\n", self::values($lines, 60));
            return ['barcodes' => $codes, 'labelled_numbers' => $labelled,
                'numbers' => self::values($labelled ?: array_merge($structured, $loose)), 'text' => $text];
        } finally {
            unlink($path);
        }
    }

    private static function ocr(string $path, float $deadline, int $mode = 11): array
    {
        $seconds = (int) min(5, ceil($deadline - microtime(true)));
        if ($seconds < 1) {
            return [];
        }
        $lines = [];
        exec('/usr/bin/timeout ' . $seconds . ' /usr/bin/tesseract ' . escapeshellarg($path)
            . ' stdout -l rus+eng --psm ' . $mode . ' 2>/dev/null', $lines);
        return self::values($lines, 300);
    }

    private static function numbers(array $lines): array
    {
        $labelled = [];
        $structured = [];
        $loose = [];
        foreach ($lines as $line) {
            $line = str_replace(["\u{2010}", "\u{2011}", "\u{2013}", "\u{2212}"], '-', $line);
            if (preg_match('/\A\s*(?:и[нм]в(?:ентарный)?\.?\s*(?:номер|№)?|inventory\s*(?:number|no\.?)|(?:[\pL.]{0,6}\h*)?№)\s*[:№#-]?\s*(\d(?:[\d -]*\d)?|[\pL]{1,10}[-\/.]\d[\pL\d._\/-]*)/iu', $line, $match)) {
                $candidate = str_replace(' ', '', $match[1]);
                if (strlen($candidate) <= 50) {
                    $labelled[] = $candidate;
                }
            }
            preg_match_all('/(?<![\pL\d])\d{2,12}\h*-\h*\d(?:[\d\h-]{0,25}\d)?(?![\pL\d])/u', $line, $matches);
            foreach ($matches[0] as $match) {
                $candidate = preg_replace('/\h/u', '', $match);
                if (strlen(str_replace('-', '', $candidate)) >= 7) {
                    $structured[] = $candidate;
                }
            }
            preg_match_all('/(?<!\d)\d{3,25}(?!\d)/u', $line, $matches);
            $loose = array_merge($loose, $matches[0]);
        }
        return [self::values($labelled), self::values($structured), self::values($loose)];
    }

    private static function values(array $lines, int $limit = 10): array
    {
        $lines = array_filter(array_map('trim', $lines), static fn(string $line): bool =>
            $line !== '' && mb_check_encoding($line, 'UTF-8') && mb_strlen($line) <= 255
            && !preg_match('/[\x00-\x1f\x7f]/u', $line));
        return array_slice(array_values(array_unique($lines)), 0, $limit);
    }
}
