<?php

namespace App\Console\Commands;

use App\Services\CourierStatusSync;
use Illuminate\Console\Command;

class SyncCourierStatus extends Command
{
    protected $signature = 'courier:sync-status {--limit=40 : How many open parcels to check}';

    protected $description = 'Update order status when a booked parcel is delivered or cancelled';

    public function handle(CourierStatusSync $sync): int
    {
        $updated = $sync->syncOpen(max(1, (int) $this->option('limit')), true);
        $this->info("Courier sync finished. {$updated} order status(es) changed.");

        return self::SUCCESS;
    }
}
