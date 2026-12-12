<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReadModel\OutboxReconciler;
use Illuminate\Console\Command;

class CacheWarmCommand extends Command
{
    protected $signature = 'ehadis:cache:warm {--chunk=200 : Number of snapshot heads per chunk}';

    protected $description = 'Maintenance-only cache warm directly from durable read_model_heads and read_model_snapshots';

    public function handle(OutboxReconciler $reconciler): int
    {
        $warmed = $reconciler->warmFromSnapshots(max(1, (int) $this->option('chunk')));
        $this->info("Warmed {$warmed} snapshot(s) into Redis without canonical JOINs.");

        return self::SUCCESS;
    }
}
