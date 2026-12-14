<?php

declare(strict_types=1);

namespace App\Console\Commands\Cache;

use App\Services\ReadModel\PreloadService;
use Illuminate\Console\Command;

class CacheWarmCommand extends Command
{
    protected $signature = 'ehadis:cache:warm
        {--tier=critical : Preload tier (critical, popular, all)}
        {--limit=500 : Maximum heads to hydrate from read_model_snapshots}';

    protected $description = 'Cold-start / maintenance preload of hot read models from durable snapshots without canonical DB joins';

    public function __construct(
        private readonly PreloadService $preloader,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $summary = $this->preloader->warmTier(
            tier: (string) ($this->option('tier') ?? 'critical'),
            limit: (int) ($this->option('limit') ?? 500),
        );

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
