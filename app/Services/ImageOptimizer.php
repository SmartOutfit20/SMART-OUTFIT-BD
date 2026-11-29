<?php

namespace App\Services;

use App\Support\UploadTemp;
use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Converts an image to WebP at the highest quality that fits a size budget.
 *
 * Strategy: try the highest-quality encodings first (lossless, then 100 -> 75) and keep the
 * first one at or below the budget. Only if even quality 75 is too big is the image scaled
 * down a little and the process repeated. Transparency and EXIF orientation are preserved.
 */
class ImageOptimizer
{
    /** Default upload budget: images are capped at 200 KB while keeping the best quality. */
    public const DEFAULT_MAX_BYTES = 200 * 1024;

    /** Encodings tried in order. 101 = lossless WebP. */
    private const QUALITIES = [101, 100, 95, 90, 85, 80, 75];

    /** Lossless is only attempted for small images (it is slow and huge for big photos). */
    private const LOSSLESS_MAX_PIXELS = 600_000;

    /** Refuse to decode images above 30 MP so GD cannot exhaust the PHP memory limit. */
    private const MAX_SOURCE_PIXELS = 30_000_000;

    public function toWebp(UploadedFile $file, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxSide = 1600, bool $square = false): string
    {
        $path = $file->getRealPath();
        $bytes = $path ? @file_get_contents($path) : false;

        if (! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('The image could not be read.');
        }

        return $this->bytesToWebp($bytes, $maxBytes, $maxSide, $square);
    }

    /** Same as toWebp(), for images that arrive as decoded binary (base64 uploads). */
    public function bytesToWebp(string $bytes, int $maxBytes = self::DEFAULT_MAX_BYTES, int $maxSide = 1600, bool $square = false): string
    {
        $info = @getimagesizefromstring($bytes);
        if (is_array($info) && ($info[0] * $info[1]) > self::MAX_SOURCE_PIXELS) {
            throw new RuntimeException('The image is too large. Please upload an image under 30 megapixels.');
        }

        $source = $this->createImage($bytes);

        if (! $source instanceof GdImage) {
            throw new RuntimeException('The image could not be processed.');
        }

        if ((imagesx($source) * imagesy($source)) > self::MAX_SOURCE_PIXELS) {
            throw new RuntimeException('The image is too large. Please upload an image under 30 megapixels.');
        }

        if ($square) {
            // Centre-crop to a square (profile photos).
            $side = min(imagesx($source), imagesy($source));
            $source = imagecrop($source, [
                'x' => intdiv(imagesx($source) - $side, 2),
                'y' => intdiv(imagesy($source) - $side, 2),
                'width' => $side,
                'height' => $side,
            ]) ?: throw new RuntimeException('The image could not be processed.');
        }

        $image = $this->orient($this->prepare($source, $maxSide), $this->orientation($bytes));
        $best = null;

        for ($attempt = 0; $attempt < 12; $attempt++) {
            $pixels = imagesx($image) * imagesy($image);

            foreach (self::QUALITIES as $quality) {
                if ($quality > 100 && $pixels > self::LOSSLESS_MAX_PIXELS) {
                    continue;
                }

                // Some GD builds reject the lossless quality flag; fall back to lossy WebP.
                try {
                    $data = $this->encode($image, $quality);
                } catch (\Throwable) {
                    continue;
                }

                $best = $data;

                if (strlen($data) <= $maxBytes) {
                    return $data;
                }
            }

            // Still too big at quality 75: shrink by 15% and try again.
            $width = max(16, (int) round(imagesx($image) * 0.85));
            $height = max(16, (int) round(imagesy($image) * 0.85));
            $image = $this->resize($image, $width, $height);
        }

        if (! is_string($best) || $best === '') {
            throw new RuntimeException('The image could not be processed.');
        }

        return $best;
    }

    /**
     * Decode image bytes with GD. Some WebP/PNG variants fail with imagecreatefromstring()
     * but still open via the format-specific loader from a temp file.
     */
    private function createImage(string $bytes): ?GdImage
    {
        $source = @imagecreatefromstring($bytes);
        if ($source instanceof GdImage) {
            return $source;
        }

        $tmp = $this->tempFile($bytes);
        if ($tmp === null) {
            return null;
        }

        try {
            $loaders = [];
            $header = substr($bytes, 0, 12);

            if (str_starts_with($header, "\x89PNG")) {
                $loaders[] = 'imagecreatefrompng';
            } elseif (str_starts_with($header, "\xFF\xD8\xFF")) {
                $loaders[] = 'imagecreatefromjpeg';
            } elseif (str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a')) {
                $loaders[] = 'imagecreatefromgif';
            } elseif (str_starts_with($header, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
                $loaders[] = 'imagecreatefromwebp';
            } elseif (str_starts_with($header, 'BM')) {
                $loaders[] = 'imagecreatefrombmp';
            }

            // Always try the common loaders as a last resort — extension/MIME can lie.
            foreach (['imagecreatefromwebp', 'imagecreatefrompng', 'imagecreatefromjpeg', 'imagecreatefromgif', 'imagecreatefrombmp'] as $fn) {
                if (! in_array($fn, $loaders, true)) {
                    $loaders[] = $fn;
                }
            }

            foreach ($loaders as $fn) {
                if (! function_exists($fn)) {
                    continue;
                }
                $image = @$fn($tmp);
                if ($image instanceof GdImage) {
                    return $image;
                }
            }
        } finally {
            @unlink($tmp);
        }

        return null;
    }

    private function tempFile(string $bytes): ?string
    {
        $tmp = @tempnam(sys_get_temp_dir(), 'img');
        if ($tmp === false) {
            $dir = UploadTemp::path();
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $tmp = @tempnam($dir, 'img');
        }

        if ($tmp === false || @file_put_contents($tmp, $bytes) === false) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }

            return null;
        }

        return $tmp;
    }

    /** Flatten palette images, keep alpha, and cap the longest side. */
    private function prepare(GdImage $image, int $maxSide): GdImage
    {
        imagepalettetotruecolor($image);

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxSide / max($width, $height));

        if ($scale < 1) {
            return $this->resize($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /** Apply the EXIF orientation so phone photos are not saved sideways. */
    private function orient(GdImage $image, int $orientation): GdImage
    {
        if ($orientation < 2 || $orientation > 8) {
            return $image;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $rotate = fn (int $angle): GdImage => imagerotate($image, $angle, 0) ?: $image;
        $flip = function (GdImage $source, int $mode): GdImage {
            imageflip($source, $mode);

            return $source;
        };

        return match ($orientation) {
            2 => $flip($image, IMG_FLIP_HORIZONTAL),
            3 => $rotate(180),
            4 => $flip($image, IMG_FLIP_VERTICAL),
            5 => $flip($rotate(-90), IMG_FLIP_HORIZONTAL),
            6 => $rotate(-90),
            7 => $flip($rotate(90), IMG_FLIP_HORIZONTAL),
            8 => $rotate(90),
            default => $image,
        };
    }

    /** EXIF orientation (1 = normal) for JPEG data, read through a temporary file. */
    private function orientation(string $bytes): int
    {
        if (! function_exists('exif_read_data') || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return 1;
        }

        $tmp = @tempnam(sys_get_temp_dir(), 'img');
        if ($tmp === false) {
            $dir = UploadTemp::path();
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $tmp = @tempnam($dir, 'img');
        }

        if ($tmp === false) {
            return 1;
        }

        $exif = false;

        try {
            if (@file_put_contents($tmp, $bytes) !== false) {
                $exif = @exif_read_data($tmp);
            }
        } finally {
            @unlink($tmp);
        }

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    private function resize(GdImage $image, int $width, int $height): GdImage
    {
        $copy = imagecreatetruecolor($width, $height);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagefill($copy, 0, 0, imagecolorallocatealpha($copy, 0, 0, 0, 127));

        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $copy;
    }

    private function encode(GdImage $image, int $quality): string
    {
        ob_start();
        $encoded = @imagewebp($image, null, $quality);
        $data = (string) ob_get_clean();

        if (! $encoded || $data === '') {
            throw new RuntimeException('The image could not be processed.');
        }

        return $data;
    }
}
