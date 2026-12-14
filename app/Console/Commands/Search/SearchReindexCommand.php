<?php

declare(strict_types=1);

namespace App\Console\Commands\Search;

use App\Services\Search\SearchReindexService;
use Illuminate\Console\Command;
use Throwable;

class SearchReindexCommand extends Command
{
    protected $signature = 'ehadis:search:reindex
        {--family=library_search : Index family (library_search, narration_search, docs_search)}
        {--locale=ar : Target locale code}
        {--rollback : Roll back alias atomically to previous standby generation}';

    protected $description = 'Zero-downtime Typesense generation reindex with per-line JSONL verification and atomic alias switch/rollback';

    public function __construct(
        private readonly SearchReindexService $reindexService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $family = (string) ($this->option('family') ?? 'library_search');
        $locale = (string) ($this->option('locale') ?? 'ar');

        try {
            $result = (bool) $this->option('rollback')
                ? $this->reindexService->rollback($family, $locale)
                : $this->reindexService->reindex($family, $locale);
        } catch (Throwable $e) {
            $this->error('Search reindex failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
