<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Models\TranslationEdition;
use App\Services\ContributorService;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class EditionCatalogProjectionBuilder implements ProjectionBuilderInterface
{
    public function __construct(
        private readonly ContributorService $contributors,
    ) {}

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'edition_catalog' && $projectionKind === 'locale';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        $ids = is_array($rawIds) ? array_values(array_filter(array_map(
            static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0,
            $rawIds
        ))) : [];

        if ($ids === []) {
            return [];
        }

        $localeRows = [];

        if (in_array($table, ['translation_editions', 'translation_edition_contributors'], true)) {
            $localeRows = DB::connection('pgsql_direct')
                ->table('translation_editions as te')
                ->join('locales as l', 'l.id', '=', 'te.locale_id')
                ->whereIn('te.id', $ids)
                ->distinct()
                ->get(['te.locale_id', 'l.code as locale_code']);
        } elseif (in_array($table, ['work_editions', 'works', 'work_authors', 'edition_contributors'], true)) {
            $query = DB::connection('pgsql_direct')
                ->table('translation_editions as te')
                ->join('locales as l', 'l.id', '=', 'te.locale_id');

            if ($table === 'edition_contributors') {
                $query->whereIn('te.work_edition_id', $ids);
            } else {
                $query->join('work_editions as we', 'we.id', '=', 'te.work_edition_id')
                    ->whereIn('we.work_id', $ids);
            }

            $localeRows = $query->distinct()->get(['te.locale_id', 'l.code as locale_code']);
        }

        $targets = [];
        foreach ($localeRows as $row) {
            $t = new ProjectionTarget('edition_catalog', (int) $row->locale_id, (string) $row->locale_code, 'locale');
            $targets[$t->key()] = $t;
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $localeRow = DB::connection('pgsql_direct')
            ->table('locales')
            ->where('id', $target->entityId)
            ->first(['id', 'code', 'enabled']);

        if ($localeRow === null || ! (bool) $localeRow->enabled) {
            return BuiltProjection::unpublishable('locale_unavailable');
        }

        $editions = TranslationEdition::query()
            ->where('locale_id', $target->entityId)
            ->where('state', 'published')
            ->orderBy('id')
            ->get();

        if ($editions->isEmpty()) {
            return BuiltProjection::unpublishable('no_published_editions');
        }

        $items = [];
        $dependencies = [];

        foreach ($editions as $edition) {
            $credits = $this->contributors->resolveForTranslationEdition($edition);
            if ($edition->work_edition_id !== null) {
                $dependencies[] = ['source_type' => 'work_edition', 'source_id' => $edition->work_edition_id];
            }
            foreach (array_merge($credits['authors'], $credits['contributors']) as $credit) {
                $dependencies[] = ['source_type' => 'person', 'source_id' => $credit['person_id']];
            }

            $items[] = [
                'id' => $edition->id,
                'public_id' => $edition->public_id,
                'code' => $edition->code,
                'kind' => $edition->kind,
                'title' => $edition->title,
                'work_edition_id' => $edition->work_edition_id,
                'license_id' => $edition->license_id,
                'source_citation_id' => $edition->source_citation_id,
                'authors' => $credits['authors'],
                'contributors' => $credits['contributors'],
            ];
        }

        return BuiltProjection::publishable([
            'locale' => (string) $localeRow->code,
            'editions' => $items,
        ], $dependencies);
    }
}
