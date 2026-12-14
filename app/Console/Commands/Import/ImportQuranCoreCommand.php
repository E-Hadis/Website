<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Services\Import\Quran\QuranCoreImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportQuranCoreCommand extends Command
{
    protected $signature = 'ehadis:import:quran-core
        {--file= : Path to verified Qur\'an core JSON file}
        {--sha256= : Expected SHA-256 checksum of the source file}
        {--script=uthmani : Script identifier (e.g. uthmani, simple)}
        {--riwaya=hafs : Riwaya identifier (e.g. hafs)}
        {--scheme=hafs_kufi_canonical : Numbering scheme code}';

    protected $description = 'Import verified Arabic Qur\'an core surahs, verses, and verbatim texts with SHA-256 verification';

    public function __construct(
        private readonly QuranCoreImporter $importer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $file = (string) ($this->option('file') ?? '');
        if ($file === '' || str_contains($file, '..') || str_contains($file, "\0")) {
            $this->error('Valid --file path is required.');

            return self::FAILURE;
        }

        try {
            $summary = $this->importer->importFromJsonFile($file, [
                'expected_sha256' => is_string($this->option('sha256')) ? $this->option('sha256') : null,
                'script' => (string) ($this->option('script') ?? 'uthmani'),
                'riwaya' => (string) ($this->option('riwaya') ?? 'hafs'),
                'scheme_code' => (string) ($this->option('scheme') ?? 'hafs_kufi_canonical'),
            ]);
        } catch (Throwable $e) {
            $this->error('Qur\'an core import failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
