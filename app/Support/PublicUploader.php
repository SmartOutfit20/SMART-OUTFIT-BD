<?php

namespace App\Support;

use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicUploader
{
    /** Strictly allowed upload extensions — prevents webshell uploads via any code path. */
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp'];

    /** Raster formats that are converted to WebP; SVG/ICO keep their format. */
    private const RASTER_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];

    /**
     * Store an uploaded file under public/uploads/{folder}/ (cPanel-friendly, no storage link).
     * Raster images are converted to WebP (max 200 KB) before they are written.
     */
    public static function store(
        UploadedFile $file,
        string $folder,
        string $fallbackExt = 'jpg',
        ?string $inputKey = null,
        int $maxSide = 1600,
        int $maxBytes = ImageOptimizer::DEFAULT_MAX_BYTES,
    ): string {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => self::errorMessage($file),
            ]);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: $fallbackExt);
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: $fallbackExt;

        // Prefer content-based extension when the filename lies (e.g. PNG saved as .webp).
        $path = $file->getRealPath();
        $binary = $path ? @file_get_contents($path) : false;

        if (! is_string($binary) || $binary === '') {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'The upload could not be read. Please try again.',
            ]);
        }

        $detected = self::detectExtension($binary);
        if ($detected) {
            $ext = $detected;
        }

        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'File extension .' . $ext . ' is not allowed. Only images are permitted (' . implode(', ', self::ALLOWED_EXTENSIONS) . ').',
            ]);
        }

        return self::save($binary, $folder, $ext, $inputKey, $maxSide, $maxBytes);
    }

    /**
     * Store raw binary (e.g. decoded base64) — bypasses PHP $_FILES / upload_tmp_dir entirely.
     */
    public static function storeBytes(
        string $binary,
        string $folder,
        string $extension,
        ?string $inputKey = null,
        int $maxSide = 1600,
        int $maxBytes = ImageOptimizer::DEFAULT_MAX_BYTES,
    ): string {
        if ($binary === '') {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'The image data was empty.',
            ]);
        }

        $ext = strtolower(preg_replace('/[^a-z0-9]/', '', $extension) ?: 'jpg');
        $detected = self::detectExtension($binary);
        if ($detected) {
            $ext = $detected;
        }

        // SECURITY: enforce strict image-only extension whitelist
        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'File type .' . $ext . ' is not allowed. Allowed: jpg, jpeg, png, gif, webp, avif, svg.',
            ]);
        }

        return self::save($binary, $folder, $ext, $inputKey, $maxSide, $maxBytes);
    }

    /** Guess a safe extension from magic bytes (ignores lying filenames). */
    private static function detectExtension(string $binary): ?string
    {
        if ($binary === '') {
            return null;
        }

        if (str_starts_with($binary, "\x89PNG")) {
            return 'png';
        }
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($binary, 'GIF87a') || str_starts_with($binary, 'GIF89a')) {
            return 'gif';
        }
        if (str_starts_with($binary, 'RIFF') && substr($binary, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (str_starts_with($binary, 'BM')) {
            return 'bmp';
        }

        return null;
    }

    /**
     * Write image data to public/uploads/{folder}/ as WebP, keeping the folder writable checks.
     */
    private static function save(
        string $binary,
        string $folder,
        string $extension,
        ?string $inputKey,
        int $maxSide = 1600,
        int $maxBytes = ImageOptimizer::DEFAULT_MAX_BYTES,
    ): string {
        $folder = trim($folder, '/');
        $dir = public_path('uploads/' . $folder);
        self::ensureDirectory($dir);

        [$binary, $ext] = self::optimizeImage($binary, $extension, $inputKey, $maxSide, $maxBytes);

        $filename = Str::uuid()->toString() . '.' . $ext;
        $dest = $dir . DIRECTORY_SEPARATOR . $filename;

        if (@file_put_contents($dest, $binary) === false) {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'Could not save the upload. On cPanel, ensure public/uploads is writable (chmod 775).',
            ]);
        }

        return 'uploads/' . $folder . '/' . $filename;
    }

    /**
     * Convert raster images to WebP (max 200 KB, best quality that fits). SVG, ICO and
     * animated GIF/WebP are passed through unchanged because GD cannot preserve them as WebP.
     *
     * @return array{0: string, 1: string} [binary, extension to store]
     */
    public static function optimizeImage(
        string $binary,
        string $extension,
        ?string $inputKey = null,
        int $maxSide = 1600,
        int $maxBytes = ImageOptimizer::DEFAULT_MAX_BYTES,
    ): array {
        $ext = strtolower(preg_replace('/[^a-z0-9]/', '', $extension) ?: 'jpg');

        if (! in_array($ext, self::RASTER_EXTENSIONS, true) || ! function_exists('imagewebp')) {
            return [$binary, $ext];
        }

        // Re-encoding an animated GIF/WebP would silently drop every frame but the first.
        if ($ext === 'gif' && self::isAnimatedGif($binary)) {
            return [$binary, $ext];
        }
        if ($ext === 'webp' && self::isAnimatedWebp($binary)) {
            return [$binary, $ext];
        }

        // Already a compact WebP — keep as-is (avoids GD choking on exotic WebP variants).
        if ($ext === 'webp' && strlen($binary) <= $maxBytes) {
            return [$binary, 'webp'];
        }

        try {
            $webp = app(ImageOptimizer::class)->bytesToWebp($binary, $maxBytes, $maxSide);

            return [$webp, 'webp'];
        } catch (\Throwable $e) {
            // Prefer uploading the original over failing the whole form when GD cannot
            // decode a still-valid browser image (common with marketplace WebP banners).
            if (self::isSafeImageBinary($binary) && strlen($binary) <= 5 * 1024 * 1024) {
                return [$binary, $ext === 'jpeg' ? 'jpg' : $ext];
            }

            throw ValidationException::withMessages([
                $inputKey ?: 'file' => $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'The image could not be processed. Please try another file.',
            ]);
        }
    }

    /** True when bytes look like a real image MIME (not a renamed executable). */
    private static function isSafeImageBinary(string $binary): bool
    {
        if ($binary === '' || ! class_exists(\finfo::class)) {
            return false;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary);

        return is_string($mime) && str_starts_with($mime, 'image/');
    }

    /** True when a WebP has the animation flag set in a VP8X chunk. */
    private static function isAnimatedWebp(string $binary): bool
    {
        if (strlen($binary) < 30 || substr($binary, 0, 4) !== 'RIFF' || substr($binary, 8, 4) !== 'WEBP') {
            return false;
        }

        // Look for VP8X chunk; bit 1 of the feature flags means animation.
        $offset = 12;
        $length = strlen($binary);

        while ($offset + 8 <= $length) {
            $chunk = substr($binary, $offset, 4);
            $size = unpack('V', substr($binary, $offset + 4, 4))[1] ?? 0;
            $payload = $offset + 8;

            if ($chunk === 'VP8X' && $payload < $length) {
                return (ord($binary[$payload]) & 0x02) === 0x02;
            }

            $offset = $payload + $size + ($size & 1); // chunks are padded to even length
            if ($size <= 0) {
                break;
            }
        }

        return false;
    }

    /** True when a GIF has more than one frame. */
    private static function isAnimatedGif(string $binary): bool
    {
        if (strlen($binary) < 13 || ! in_array(substr($binary, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return false;
        }

        $length = strlen($binary);
        $offset = 13;

        $packed = ord($binary[10]);
        if ($packed & 0x80) {
            $offset += 3 * (1 << (($packed & 0x07) + 1));
        }

        $frames = 0;

        while ($offset < $length) {
            $block = ord($binary[$offset]);

            if ($block === 0x3B) { // trailer
                break;
            }

            if ($block === 0x2C) { // image descriptor
                if (++$frames > 1) {
                    return true;
                }

                if ($offset + 10 > $length) {
                    return false;
                }

                $imagePacked = ord($binary[$offset + 9]);
                $offset += 10;

                if ($imagePacked & 0x80) {
                    $offset += 3 * (1 << (($imagePacked & 0x07) + 1));
                }

                $offset++; // LZW minimum code size
                $offset = self::skipGifSubBlocks($binary, $offset);
                continue;
            }

            if ($block === 0x21) { // extension
                $offset += 2;
                $offset = self::skipGifSubBlocks($binary, $offset);
                continue;
            }

            return false;
        }

        return false;
    }

    private static function skipGifSubBlocks(string $binary, int $offset): int
    {
        $length = strlen($binary);

        while ($offset < $length) {
            $size = ord($binary[$offset]);
            $offset++;

            if ($size === 0) {
                return $offset;
            }

            $offset += $size;
        }

        return $offset;
    }

    /**
     * Resolve a single file from multipart OR from base64 fields ({key}_b64 + {key}_name).
     * Base64 path avoids UPLOAD_ERR_NO_TMP_DIR on broken cPanel temp configs.
     */
    public static function fromRequest(Request $request, string $key): ?UploadedFile
    {
        $file = $request->file($key);

        if ($file instanceof UploadedFile) {
            if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                // fall through to base64
            } elseif (! $file->isValid()) {
                // Prefer base64 fallback when the server temp dir is missing.
                if ($file->getError() === UPLOAD_ERR_NO_TMP_DIR && $request->filled($key . '_b64')) {
                    return null; // caller should use fromRequestBytes
                }
                throw ValidationException::withMessages([
                    $key => self::errorMessage($file),
                ]);
            } else {
                return $file;
            }
        }

        return null;
    }

    /**
     * Decode optional base64 payload posted as {key}_b64 (+ optional {key}_name).
     *
     * @return array{0: string, 1: string}|null [binary, extension]
     */
    public static function decodeBase64Payload(string $b64, string $name = 'upload.jpg', ?string $inputKey = null): ?array
    {
        $b64 = trim($b64);
        if ($b64 === '') {
            return null;
        }

        if (preg_match('/^data:([^;]+);base64,(.+)$/s', $b64, $m)) {
            $b64 = $m[2];
        }

        $binary = base64_decode($b64, true);
        if ($binary === false || $binary === '') {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'Could not decode the uploaded image. Please try another file.',
            ]);
        }

        // 12MB decoded soft limit
        if (strlen($binary) > 12 * 1024 * 1024) {
            throw ValidationException::withMessages([
                $inputKey ?: 'file' => 'The image is too large. Please use a file under 10MB.',
            ]);
        }

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'jpg');
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'jpg';

        // SECURITY: enforce strict image-only extension whitelist on base64 path
        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            $ext = 'jpg'; // safely coerce to jpg rather than reject
        }

        return [$binary, $ext];
    }

    /**
     * Decode optional base64 payload from request.
     *
     * @return array{0: string, 1: string}|null [binary, extension]
     */
    public static function bytesFromRequest(Request $request, string $key): ?array
    {
        $b64 = $request->input($key . '_b64');
        if (! is_string($b64) || trim($b64) === '') {
            return null;
        }

        $name = (string) $request->input($key . '_name', 'upload.jpg');

        return self::decodeBase64Payload($b64, $name, $key);
    }

    /**
     * Multipart file or base64 → stored public relative path, or null if nothing sent.
     */
    public static function storeFromRequest(
        Request $request,
        string $key,
        string $folder,
        string $fallbackExt = 'jpg',
        int $maxSide = 1600,
        int $maxBytes = ImageOptimizer::DEFAULT_MAX_BYTES,
    ): ?string {
        // 1. Prefer Base64 payload if provided (bypasses server temp dir entirely)
        $bytes = self::bytesFromRequest($request, $key);
        if ($bytes) {
            return self::storeBytes($bytes[0], $folder, $bytes[1] ?: $fallbackExt, $key, $maxSide, $maxBytes);
        }

        // 2. Otherwise process multipart file
        $file = self::fromRequest($request, $key);
        if ($file) {
            return self::store($file, $folder, $fallbackExt, $key, $maxSide, $maxBytes);
        }

        // Surface multipart temp-dir failures when no base64 fallback was provided.
        $raw = $request->file($key);
        if ($raw instanceof UploadedFile && $raw->getError() !== UPLOAD_ERR_NO_FILE && ! $raw->isValid()) {
            throw ValidationException::withMessages([
                $key => self::errorMessage($raw),
            ]);
        }

        return null;
    }

    /**
     * @return list<UploadedFile>
     */
    public static function manyFromRequest(Request $request, string $key): array
    {
        $files = $request->file($key);

        if ($files === null) {
            return [];
        }

        if (! is_array($files)) {
            $files = [$files];
        }

        $valid = [];
        foreach ($files as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }
            if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (! $file->isValid()) {
                throw ValidationException::withMessages([
                    "{$key}.{$index}" => self::errorMessage($file),
                ]);
            }
            $valid[] = $file;
        }

        return $valid;
    }

    /**
     * Product multi-image: multipart and/or images_b64[] + images_name[].
     *
     * @return list<string> stored relative paths
     */
    public static function storeManyFromRequest(Request $request, string $key, string $folder): array
    {
        $paths = [];

        // 1. Process Base64 image array if present
        $b64List = $request->input($key . '_b64', []);
        $nameList = $request->input($key . '_name', []);
        if (! is_array($b64List)) {
            $b64List = $b64List ? [$b64List] : [];
        }
        if (! is_array($nameList)) {
            $nameList = $nameList ? [$nameList] : [];
        }

        if ($b64List !== []) {
            foreach ($b64List as $i => $b64) {
                if (! is_string($b64) || trim($b64) === '') {
                    continue;
                }
                $name = (string) ($nameList[$i] ?? ('image_' . $i . '.jpg'));
                $decoded = self::decodeBase64Payload($b64, $name, "{$key}.{$i}");
                if ($decoded) {
                    $paths[] = self::storeBytes($decoded[0], $folder, $decoded[1], "{$key}.{$i}");
                }
            }

            if ($paths !== []) {
                return $paths;
            }
        }

        // 2. Process standard multipart files
        try {
            foreach (self::manyFromRequest($request, $key) as $index => $file) {
                $paths[] = self::store($file, $folder, 'jpg', "{$key}.{$index}");
            }
        } catch (ValidationException $e) {
            // If temp dir is broken, fall through if any paths were saved
            if ($paths === []) {
                throw $e;
            }
        }

        return $paths;
    }

    public static function delete(?string $path): void
    {
        if (! $path || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        $relative = ltrim($path, '/');
        if (! str_starts_with($relative, 'uploads/')) {
            return;
        }

        $full = public_path($relative);
        if (is_file($full)) {
            @unlink($full);
        }
    }

    private static function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw ValidationException::withMessages([
                'file' => 'Could not create upload folder. On cPanel, create public/uploads and set permissions to 775.',
            ]);
        }

        if (! is_writable($dir)) {
            throw ValidationException::withMessages([
                'file' => 'Upload folder is not writable. On cPanel, set public/uploads to chmod 775 (or 755 if owned by the PHP user).',
            ]);
        }
    }

    private static function errorMessage(UploadedFile $file): string
    {
        $tmp = str_replace('\\', '/', UploadTemp::path());

        return match ($file->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The image is larger than the server allows. Raise upload_max_filesize / post_max_size in cPanel (try 16M), or use a smaller file.',
            UPLOAD_ERR_PARTIAL => 'The image upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'PHP temporary folder is missing on this server. In cPanel → MultiPHP INI Editor set upload_tmp_dir to ' . $tmp . ' (and chmod 775 that folder), then retry. DeshiMart also sends images as base64 to work around this.',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded file. Check disk space and permissions.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension blocked the upload.',
            default => 'The image failed to upload (error ' . $file->getError() . ').',
        };
    }
}
