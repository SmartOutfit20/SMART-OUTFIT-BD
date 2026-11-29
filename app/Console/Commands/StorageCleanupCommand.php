<?php

namespace App\Console\Commands;

use App\Services\StorageCleanup;
use Illuminate\Console\Command;

class StorageCleanupCommand extends Command
{
    protected $signature = 'storage:cleanup {--force : Run even when automatic cleanup is disabled in admin}';

    protected $description = 'Remove unused uploads and clear stale framework cache, views, sessions, and old logs';

    public function handle(StorageCleanup $cleanup): int
    {
        if (! $this->option('force') && ! $cleanup->autoEnabled()) {
            $this->info('Automatic storage cleanup is disabled in admin settings.');

            return self::SUCCESS;
        }

        $result = $cleanup->run();

        $this->info(sprintf(
            'Storage cleanup finished. %d file(s) removed, %s freed.',
            $result['total_files'],
            $result['total_label'],
        ));

        return self::SUCCESS;
    }
}
