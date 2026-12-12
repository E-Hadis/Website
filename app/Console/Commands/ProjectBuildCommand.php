<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReadModel\Builders\DictionaryProjectionBuilder;
use App\Services\ReadModel\ProjectionTarget;
use App\Services\ReadModel\ProjectionWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProjectBuildCommand extends Command
{
    protected $signature = 'ehadis:project:build
        {type : Entity type (dict, data_source, person, work)}
        {id? : Optional entity ID}
        {--kind=detail : Projection kind (detail, locales, licenses)}
        {--locale=global : Target locale}';

    protected $description = 'Idempotently build read-model snapshot(s) and update Redis head';

    public function handle(ProjectionWorker $worker): int
    {
        $type = (string) $this->argument('type');
        $rawId = $this->argument('id');
        $kind = (string) $this->option('kind');
        $locale = (string) $this->option('locale');

        if ($type === 'dict') {
            $id = $rawId !== null ? (int) $rawId : ($kind === 'licenses'
                ? DictionaryProjectionBuilder::ENTITY_ID_LICENSES
                : DictionaryProjectionBuilder::ENTITY_ID_LOCALES);

            $dictKind = $rawId === null && $kind === 'detail' ? 'locales' : $kind;
            $worker->buildAndPublishTarget(new ProjectionTarget('dict', $id, $locale, $dictKind));
            $this->info("Built dictionary projection [{$dictKind}].");

            return self::SUCCESS;
        }

        if ($rawId !== null) {
            $worker->buildAndPublishTarget(new ProjectionTarget($type, (int) $rawId, $locale, $kind));
            $this->info("Built projection [{$type}:{$rawId}:{$locale}:{$kind}].");

            return self::SUCCESS;
        }

        $table = match ($type) {
            'data_source' => 'data_sources',
            'person' => 'persons',
            'work' => 'works',
            default => null,
        };

        if ($table === null) {
            $this->error("Unsupported projection type [{$type}].");

            return self::FAILURE;
        }

        $count = 0;
        DB::connection('pgsql_direct')
            ->table($table)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($worker, $type, $locale, $kind, &$count): void {
                foreach ($rows as $row) {
                    $worker->buildAndPublishTarget(new ProjectionTarget($type, (int) $row->id, $locale, $kind));
                    $count++;
                }
            });

        $this->info("Built {$count} [{$type}] projection(s).");

        return self::SUCCESS;
    }
}
