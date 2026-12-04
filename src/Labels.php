<?php

namespace GlpiPlugin\Maxinventory;

final class Labels
{
    public static function read(string $bytes, string $directory): array
    {
        $path = tempnam($directory, 'photo-');
        if ($path === false) {
            throw new \RuntimeException('Cannot allocate temporary photo');
        }
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Cannot save temporary photo');
            }
            $file = escapeshellarg($path);
            $barcodes = [];
            exec('/usr/bin/timeout 10 /usr/bin/zbarimg --quiet --raw ' . $file . ' 2>/dev/null', $barcodes);
            $codes = array_values(array_unique(array_filter(array_map('trim', $barcodes), static fn ($code) => $code !== '')));
            if ($codes) {
                return array_slice($codes, 0, 10);
            }

            $lines = [];
            exec('/usr/bin/timeout 15 /usr/bin/tesseract ' . $file . ' stdout -l rus+eng --psm 11 2>/dev/null', $lines);
            $text = implode("\n", $lines);
            preg_match_all('/(?<!\d)\d{4,25}(?!\d)/u', $text, $matches);
            return array_slice(array_values(array_unique($matches[0])), 0, 10);
        } finally {
            unlink($path);
        }
    }
}
