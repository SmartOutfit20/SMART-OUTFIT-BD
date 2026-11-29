<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use Illuminate\Support\Facades\File;

class StorageCleanup
{
    /** Log files older than this are removed during cleanup. */
    private const LOG_MAX_AGE_DAYS = 14;

    /** Session files older than this are removed (avoids wiping active sessions). */
    private const SESSION_MAX_AGE_DAYS = 7;

    public function __construct(
        private MediaLibrary $media,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        $all = $this->media->all();
        $orphans = $all->where('usage_count', 0);

        $uploadBytes = (int) $all->sum('size');
        $orphanBytes = (int) $orphans->sum('size');

        $cache = $this->directoryStats(storage_path('framework/cache/data'));
        $views = $this->directoryStats(storage_path('framework/views'));
        $sessions = $this->oldSessionStats();
        $logs = $this->oldLogStats();

        return [
            'uploads' => [
                'files'       => $all->count(),
                'bytes'       => $uploadBytes,
                'bytes_label' => $this->media->formatBytes($uploadBytes),
            ],
            'orphans' => [
                'files'       => $orphans->count(),
                'bytes'       => $orphanBytes,
                'bytes_label' => $this->media->formatBytes($orphanBytes),
            ],
            'framework_cache' => $this->withLabel($cache),
            'compiled_views'  => $this->withLabel($views),
            'sessions'        => $this->withLabel($sessions),
            'old_logs'        => $this->withLabel($logs),
            'reclaimable_bytes' => $orphanBytes + $cache['bytes'] + $views['bytes'] + $sessions['bytes'] + $logs['bytes'],
            'reclaimable_label' => $this->media->formatBytes(
                $orphanBytes + $cache['bytes'] + $views['bytes'] + $sessions['bytes'] + $logs['bytes']
            ),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastRun(): ?array
    {
        $raw = Setting::get('storage_cleanup_last_run');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function autoEnabled(): bool
    {
        return Setting::get('storage_cleanup_auto_enabled', '1') === '1';
    }

    public function setAutoEnabled(bool $enabled): void
    {
        Setting::put('storage_cleanup_auto_enabled', $enabled ? '1' : '0');
    }

    /**
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $orphanResult = $this->deleteOrphanUploads();
        $cacheResult = $this->cleanDirectory(storage_path('framework/cache/data'));
        $viewsResult = $this->cleanDirectory(storage_path('framework/views'));
        $sessionsResult = $this->cleanOldFiles(
            storage_path('framework/sessions'),
            now()->subDays(self::SESSION_MAX_AGE_DAYS)->getTimestamp(),
        );
        $logsResult = $this->cleanOldLogFiles();

        $totalBytes = $orphanResult['bytes']
            + $cacheResult['bytes']
            + $viewsResult['bytes']
            + $sessionsResult['bytes']
            + $logsResult['bytes'];

        $totalFiles = $orphanResult['files']
            + $cacheResult['files']
            + $viewsResult['files']
            + $sessionsResult['files']
            + $logsResult['files'];

        $payload = [
            'at'            => now()->toIso8601String(),
            'at_label'      => now()->translatedFormat('d M Y, h:i A'),
            'total_files'   => $totalFiles,
            'total_bytes'   => $totalBytes,
            'total_label'   => $this->media->formatBytes($totalBytes),
            'orphans'       => $orphanResult,
            'framework_cache' => $cacheResult,
            'compiled_views'  => $viewsResult,
            'sessions'        => $sessionsResult,
            'old_logs'        => $logsResult,
        ];

        Setting::put('storage_cleanup_last_run', json_encode($payload));

        return $payload;
    }

    /** @return array{files: int, bytes: int} */
    private function deleteOrphanUploads(): array
    {
        $files = 0;
        $bytes = 0;

        foreach ($this->media->all()->where('usage_count', 0) as $item) {
            $path = $item['path'] ?? null;
            if (! is_string($path) || $path === '') {
                continue;
            }

            $size = (int) ($item['size'] ?? 0);
            PublicUploader::delete($path);
            $files++;
            $bytes += $size;
        }

        $this->removeEmptyUploadDirs(public_path('uploads'));

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function removeEmptyUploadDirs(string $root): void
    {
        if (! is_dir($root)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if (! $file->isDir()) {
                continue;
            }

            $path = $file->getPathname();
            if (@scandir($path) === ['.', '..']) {
                @rmdir($path);
            }
        }
    }

    /** @return array{files: int, bytes: int} */
    private function cleanDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;

        foreach (File::allFiles($directory) as $file) {
            if ($file->getFilename() === '.gitignore') {
                continue;
            }

            $bytes += (int) $file->getSize();
            File::delete($file->getPathname());
            $files++;
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return array{files: int, bytes: int} */
    private function cleanOldFiles(string $directory, int $olderThanTimestamp): array
    {
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;

        foreach (File::files($directory) as $file) {
            if ($file->getFilename() === '.gitignore') {
                continue;
            }

            if ($file->getMTime() >= $olderThanTimestamp) {
                continue;
            }

            $bytes += (int) $file->getSize();
            File::delete($file->getPathname());
            $files++;
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return array{files: int, bytes: int} */
    private function cleanOldLogFiles(): array
    {
        $directory = storage_path('logs');
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $cutoff = now()->subDays(self::LOG_MAX_AGE_DAYS)->getTimestamp();
        $files = 0;
        $bytes = 0;

        foreach (File::files($directory) as $file) {
            $name = $file->getFilename();
            if ($name === '.gitignore' || $name === 'laravel.log') {
                continue;
            }

            if ($file->getMTime() >= $cutoff) {
                continue;
            }

            $bytes += (int) $file->getSize();
            File::delete($file->getPathname());
            $files++;
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return array{files: int, bytes: int} */
    private function oldSessionStats(): array
    {
        $cutoff = now()->subDays(self::SESSION_MAX_AGE_DAYS)->getTimestamp();

        return $this->filesOlderThan(storage_path('framework/sessions'), $cutoff);
    }

    /** @return array{files: int, bytes: int} */
    private function filesOlderThan(string $directory, int $olderThanTimestamp): array
    {
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;

        foreach (File::files($directory) as $file) {
            if ($file->getFilename() === '.gitignore') {
                continue;
            }

            if ($file->getMTime() >= $olderThanTimestamp) {
                continue;
            }

            $files++;
            $bytes += (int) $file->getSize();
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return array{files: int, bytes: int} */
    private function oldLogStats(): array
    {
        $directory = storage_path('logs');
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $cutoff = now()->subDays(self::LOG_MAX_AGE_DAYS)->getTimestamp();
        $files = 0;
        $bytes = 0;

        foreach (File::files($directory) as $file) {
            $name = $file->getFilename();
            if ($name === '.gitignore' || $name === 'laravel.log') {
                continue;
            }

            if ($file->getMTime() >= $cutoff) {
                continue;
            }

            $files++;
            $bytes += (int) $file->getSize();
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return array{files: int, bytes: int} */
    private function directoryStats(string $directory): array
    {
        if (! is_dir($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;

        foreach (File::allFiles($directory) as $file) {
            if ($file->getFilename() === '.gitignore') {
                continue;
            }

            $files++;
            $bytes += (int) $file->getSize();
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * @param  array{files: int, bytes: int}  $stats
     * @return array{files: int, bytes: int, bytes_label: string}
     */
    private function withLabel(array $stats): array
    {
        return [
            'files'       => $stats['files'],
            'bytes'       => $stats['bytes'],
            'bytes_label' => $this->media->formatBytes($stats['bytes']),
        ];
    }
}
