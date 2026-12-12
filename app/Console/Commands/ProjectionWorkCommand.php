<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ProjectionWorkCommand extends Command
{
    protected $signature = 'ehadis:projection:work {--once : Process one cycle and exit}';

    protected $description = 'Consume transactional outbox events and update read-model snapshots and Redis';

    public function handle(): int
    {
        $this->info('e-hadis projection worker skeleton initialized (TASK-0110 implements full outbox loop).');

        if ($this->option('once')) {
            return self::SUCCESS;
        }

        while (true) {
            sleep(5);
        }
    }
}
