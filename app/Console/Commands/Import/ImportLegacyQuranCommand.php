<?php

declare(strict_types=1);

namespace App\Console\Commands\Import;

use App\Services\Import\Legacy\LegacyOwnerQuranImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportLegacyQuranCommand extends Command
{
    protected $signature = 'ehadis:import:legacy
        {--data-dir= : Path to legacy database/data directory containing surah.json and verses.json}
        {--audio-dir= : Optional path to legacy audio directory containing ar/ and tr/ mp3 folders}
        {--rights-state=restricted : Rights gate state (verified or restricted)}
        {--limit-surahs= : Optional max surah number to import}';

    protected $description = 'Import legacy/owner Qur\'an JSON dataset (ar/tr/Latin) and optional audio metadata into canonical tables';

    public function __construct(
        private readonly LegacyOwnerQuranImporter $importer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dataDir = (string) ($this->option('data-dir') ?? '');
        if ($dataDir === '' || str_contains($dataDir, '..') || str_contains($dataDir, "\0")) {
            $this->error('Valid --data-dir is required.');

            return self::FAILURE;
        }

        $limitOpt = $this->option('limit-surahs');

        try {
            $summary = $this->importer->importFromDirectory($dataDir, [
                'rights_state' => (string) ($this->option('rights-state') ?? 'restricted'),
                'audio_dir' => is_string($this->option('audio-dir')) ? $this->option('audio-dir') : null,
                'limit_surahs' => is_numeric($limitOpt) ? (int) $limitOpt : null,
            ]);
        } catch (Throwable $e) {
            $this->error('Legacy import failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
