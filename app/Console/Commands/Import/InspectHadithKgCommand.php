<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Services\Import\SourceRegistryService;
use App\Services\Import\SqliteInspector;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class InspectHadithKgCommand extends Command
{
    protected $signature = 'ehadis:import:inspect
        {path? : Path to the SQLite source database}
        {--source-key=hadith-kg : Canonical data_sources.key}
        {--external-version=pinned : Upstream dataset version/revision label}
        {--expected-sha256= : Expected SHA-256 hex digest (aborts on mismatch)}
        {--data-report= : Optional path to upstream DATA_REPORT.md for row-count cross-check}
        {--output=docs/imports/manifest.json : Output path for manifest JSON (use "none" to skip writing)}
        {--register-source : Register pinned source_versions row in PostgreSQL}';

    protected $description = 'Inspect a Hadith-KG SQLite database in read-only mode, verify SHA-256, and generate manifest.json';

    public function __construct(
        private readonly SqliteInspector $inspector,
        private readonly SourceRegistryService $registry,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawPath = $this->argument('path');
        $path = is_string($rawPath) && $rawPath !== ''
            ? $rawPath
            : (string) config('imports.hadith_kg.default_path');

        if ($this->containsPathTraversal($path)) {
            $this->error("Invalid path (path traversal rejected): [{$path}].");

            return self::FAILURE;
        }

        $sourceKey = (string) $this->option('source-key');
        $externalVersion = (string) $this->option('external-version');
        $expectedSha256 = $this->option('expected-sha256');
        $expectedSha256 = is_string($expectedSha256) && $expectedSha256 !== '' ? $expectedSha256 : null;

        $dataReportOption = $this->option('data-report');
        $dataReportPath = is_string($dataReportOption) && $dataReportOption !== ''
            ? $dataReportOption
            : null;

        $outputOption = (string) $this->option('output');
        if ($outputOption !== 'none' && $this->containsPathTraversal($outputOption)) {
            $this->error("Invalid output path (path traversal rejected): [{$outputOption}].");

            return self::FAILURE;
        }

        try {
            $manifest = $this->inspector->inspect(
                path: $path,
                expectedSha256: $expectedSha256,
                dataReportPath: $dataReportPath,
                sourceKey: $sourceKey,
                externalVersion: $externalVersion,
                sampleLimit: (int) config('imports.max_sample_rows', 20),
            );
        } catch (Throwable $e) {
            $this->error('Inspect failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($outputOption !== 'none') {
            $this->writeManifest($outputOption, $manifest);
            $this->info("Manifest written to: {$outputOption}");
        }

        if ((bool) $this->option('register-source')) {
            $reg = $this->registry->register(
                sourceKey: $sourceKey,
                externalVersion: $externalVersion,
                sha256: (string) $manifest['sha256'],
                rawUri: $path,
                manifest: $manifest,
            );

            $status = $reg['created'] ? 'created' : 'existing';
            $this->info("Registered source_version #{$reg['source_version']->id} ({$status}) for source [{$sourceKey}].");
        }

        $this->writeInspectLog($manifest);

        $this->line(sprintf(
            'SHA-256: %s | Tables: %d | Offset: %s | Peak RAM: %.2f MB',
            (string) $manifest['sha256'],
            (int) $manifest['table_count'],
            (string) ($manifest['offset_convention']['detected'] ?? 'unknown'),
            (float) $manifest['memory_peak_mb'],
        ));

        return self::SUCCESS;
    }

    private function containsPathTraversal(string $path): bool
    {
        return str_contains($path, '..') || str_contains($path, "\0");
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function writeManifest(string $outputPath, array $manifest): void
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create manifest directory [{$dir}].");
        }

        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($outputPath, $json."\n") === false) {
            throw new RuntimeException("Unable to write manifest to [{$outputPath}].");
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function writeInspectLog(array $manifest): void
    {
        $logPath = storage_path('logs/import-inspect-'.now()->format('Y-m-d').'.log');

        $summary = [
            'inspected_at' => $manifest['inspected_at'],
            'source_key' => $manifest['source_key'],
            'sha256' => $manifest['sha256'],
            'byte_size' => $manifest['byte_size'],
            'table_count' => $manifest['table_count'],
            'offset_convention' => $manifest['offset_convention']['detected'] ?? 'unknown',
            'pos_zero_verified' => $manifest['pos_zero_semantics']['verified'] ?? false,
            'memory_peak_mb' => $manifest['memory_peak_mb'],
        ];

        @file_put_contents(
            $logPath,
            json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
            FILE_APPEND
        );
    }
}
