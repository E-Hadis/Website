<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReadModel\ProjectionWorker;
use Illuminate\Console\Command;

class ProjectionWorkCommand extends Command
{
    protected $signature = 'ehadis:projection:work
        {--once : Drain available outbox events once and exit}
        {--batch= : Override batch size}';

    /** @var array<int, string> */
    protected $aliases = ['ehadis:outbox:work'];

    protected $description = 'Consume transactional outbox events and update read-model snapshots and Redis';

    public function handle(ProjectionWorker $worker): int
    {
        $batch = $this->option('batch');
        $batchSize = is_numeric($batch) ? (int) $batch : null;

        if ($this->option('once')) {
            $total = 0;
            while (($processed = $worker->runOnce($batchSize)) > 0) {
                $total += $processed;
            }
            $this->info("Processed {$total} outbox event(s).");

            return self::SUCCESS;
        }

        $running = true;

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $stop = static function () use (&$running): void {
                $running = false;
            };
            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGINT, $stop);
        }

        $sleepUs = max(50, (int) config('read_models.outbox.poll_sleep_ms', 250)) * 1000;

        while ($running) {
            $processed = $worker->runOnce($batchSize);
            if ($processed === 0) {
                usleep($sleepUs);
            }
        }

        return self::SUCCESS;
    }
}
