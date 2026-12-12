<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReadModel\OutboxReconciler;
use Illuminate\Console\Command;

class ReconcileCommand extends Command
{
    protected $signature = 'ehadis:reconcile
        {--include-dead-letter : Also reset dead_lettered Redis sinks for retry}
        {--chunk=200 : Number of read_model_heads rows per chunk}';

    protected $description = 'Reconcile durable read_model_heads with Redis and replay retryable outbox sinks';

    public function handle(OutboxReconciler $reconciler): int
    {
        $summary = $reconciler->reconcile(
            includeDeadLetter: (bool) $this->option('include-dead-letter'),
            chunkSize: max(1, (int) $this->option('chunk')),
        );

        $this->info(sprintf(
            'Reconciled %d head(s), repaired %d Redis target(s), re-armed %d sink(s).',
            $summary['checked_heads'],
            $summary['repaired_redis'],
            $summary['retried_sinks'],
        ));

        return self::SUCCESS;
    }
}
