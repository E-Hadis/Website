<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ProjectionWorkCommand extends Command
{
    protected $signature = 'ehadis:projection:work {--once : Process one cycle and exit}';

    protected $description = 'Consume transactional outbox events and update read-model snapshots and Redis';

    public function handle(): int
    {
        $this->info('e-hadis projection worker skeleton initialized (outbox loop pending).');

        if ($this->option('once')) {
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

        while ($running) {
            sleep(5);
        }

        return self::SUCCESS;
    }
}
