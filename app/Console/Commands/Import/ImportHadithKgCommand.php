<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Models\SourceVersion;
use App\Services\Import\ImportPipeline;
use Illuminate\Console\Command;
use Throwable;

class ImportHadithKgCommand extends Command
{
    protected $signature = 'ehadis:import:hadith-kg
        {--source-version= : source_versions.id or sha256 prefix (defaults to latest hadith-kg version)}
        {--path= : Override SQLite file path (defaults to source_version.raw_uri or config)}
        {--step= : Run only a specific registered step}
        {--chunk=2000 : Chunk size per transaction}
        {--limit= : Optional max rows per step (sample import)}
        {--resume : Resume from the last incomplete import_runs checkpoint}';

    protected $description = 'Run the Hadith-KG import pipeline in deterministic §8 order with COPY staging, checkpointing, and quarantine';

    public function __construct(
        private readonly ImportPipeline $pipeline,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $sourceVersion = $this->resolveSourceVersion();
        if (! $sourceVersion instanceof SourceVersion) {
            $this->error('No registered source_versions record found. Run ehadis:import:inspect --register-source first.');

            return self::FAILURE;
        }

        $pathOption = $this->option('path');
        $sqlitePath = is_string($pathOption) && $pathOption !== ''
            ? $pathOption
            : (string) ($sourceVersion->raw_uri ?: config('imports.hadith_kg.default_path'));

        if (str_contains($sqlitePath, '..') || str_contains($sqlitePath, "\0")) {
            $this->error("Invalid SQLite path: [{$sqlitePath}].");

            return self::FAILURE;
        }

        $stepOption = $this->option('step');
        $limitOption = $this->option('limit');

        try {
            $report = $this->pipeline->execute($sourceVersion, $sqlitePath, [
                'step' => is_string($stepOption) && $stepOption !== '' ? $stepOption : null,
                'chunk_size' => (int) $this->option('chunk'),
                'limit' => is_numeric($limitOption) ? (int) $limitOption : null,
                'resume' => (bool) $this->option('resume'),
            ]);
        } catch (Throwable $e) {
            $this->error('Import failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }

    private function resolveSourceVersion(): ?SourceVersion
    {
        $opt = $this->option('source-version');
        if (is_string($opt) && $opt !== '') {
            if (ctype_digit($opt)) {
                return SourceVersion::query()->find((int) $opt);
            }

            return SourceVersion::query()
                ->where('sha256', 'like', strtolower(trim($opt)).'%')
                ->orderByDesc('id')
                ->first();
        }

        return SourceVersion::query()
            ->whereHas('source', static fn ($q) => $q->where('key', 'hadith-kg'))
            ->orderByDesc('id')
            ->first();
    }
}
