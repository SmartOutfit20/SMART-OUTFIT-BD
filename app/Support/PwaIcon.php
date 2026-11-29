<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/** Square PNG icons for the installed PWA, drawn from the site favicon. */
class PwaIcon
{
    public static function png(int $size): string
    {
        $source = self::sourcePath();
        $stamp = is_file($source) ? (string) filemtime($source) : '0';
        $dir = storage_path('app/pwa-icons');
        $cache = $dir.DIRECTORY_SEPARATOR.md5($source.'|'.$stamp.'|'.$size).'.png';

        if (is_file($cache)) {
            $cached = file_get_contents($cache);
            if ($cached !== false && $cached !== '') {
                return $cached;
            }
        }

        $png = self::render($source, $size);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($cache, $png);

        return $png;
    }

    private static function sourcePath(): string
    {
        $file = branding_favicon_file();
        if ($file) {
            $path = Storage::disk('branding')->path($file);
            if (is_file($path)) {
                return $path;
            }
        }

        foreach ([public_path('images/app/icon-512.png'), public_path('images/app/icon-192.png')] as $fallback) {
            if (is_file($fallback)) {
                return $fallback;
            }
        }

        return public_path('images/app/icon-192.png');
    }

    private static function render(string $source, int $size): string
    {
        $raw = is_file($source) ? file_get_contents($source) : false;
        $image = ($raw !== false && $raw !== '') ? @imagecreatefromstring($raw) : false;

        if ($image === false) {
            $fallback = public_path('images/app/icon-512.png');
            if (is_file($fallback) && $fallback !== $source) {
                return self::render($fallback, $size);
            }

            $blank = imagecreatetruecolor($size, $size);
            $white = imagecolorallocate($blank, 255, 255, 255);
            imagefilledrectangle($blank, 0, 0, $size, $size, $white);
            ob_start();
            imagepng($blank);
            $out = (string) ob_get_clean();
            imagedestroy($blank);

            return $out;
        }

        $srcW = imagesx($image);
        $srcH = imagesy($image);
        $canvas = imagecreatetruecolor($size, $size);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $size, $size, $white);

        $box = (int) round($size * 0.82);
        $scale = min($box / max($srcW, 1), $box / max($srcH, 1));
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));
        $dstX = (int) round(($size - $dstW) / 2);
        $dstY = (int) round(($size - $dstH) / 2);
        imagecopyresampled($canvas, $image, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        imagepng($canvas);
        $out = (string) ob_get_clean();
        imagedestroy($canvas);
        imagedestroy($image);

        return $out;
    }
}
