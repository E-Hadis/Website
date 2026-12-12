<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use App\Services\Slug\SlugTargetStatusResolver;
use Illuminate\Support\Facades\DB;

final class SlugResolverProjectionBuilder implements ProjectionBuilderInterface
{
    public function __construct(
        private readonly SlugTargetStatusResolver $statusResolver,
    ) {}

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'slug' && array_key_exists($projectionKind, SlugTargetStatusResolver::ENTITY_FK_COLUMNS);
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        if (! is_array($rawIds) || $rawIds === []) {
            return [];
        }

        $ids = array_values(array_filter(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $rawIds
        ), static fn (int $id): bool => $id > 0));

        if ($ids === []) {
            return [];
        }

        if ($table === 'works' || $table === 'persons') {
            $fkCol = $table === 'works' ? 'work_id' : 'person_id';
            $entityType = $table === 'works' ? 'work' : 'person';

            $rows = DB::connection('pgsql_direct')
                ->table('localized_slugs as ls')
                ->join('locales as l', 'l.id', '=', 'ls.locale_id')
                ->where('ls.entity_type', $entityType)
                ->whereIn('ls.'.$fkCol, $ids)
                ->get(['ls.id', 'l.code as locale_code', 'ls.entity_type']);

            $targets = [];
            foreach ($rows as $row) {
                $t = new ProjectionTarget('slug', (int) $row->id, (string) $row->locale_code, (string) $row->entity_type);
                $targets[$t->key()] = $t;
            }

            return array_values($targets);
        }

        if ($table !== 'localized_slugs') {
            return [];
        }

        $slugIds = $ids;

        $changedRows = DB::connection('pgsql_direct')
            ->table('localized_slugs')
            ->whereIn('id', $slugIds)
            ->get(['id', 'locale_id', 'entity_type', 'surah_id', 'hadith_id', 'topic_id', 'person_id', 'work_id', 'commentary_id']);

        $targets = [];

        foreach ($changedRows as $row) {
            $fkColumn = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[(string) $row->entity_type] ?? null;
            if ($fkColumn === null) {
                continue;
            }

            $targetId = (int) $row->{$fkColumn};

            // Rebuild ALL aliases belonging to the same (locale_id, entity_type, target_id)
            // so retired aliases always point directly (1 hop) to the latest canonical slug.
            $siblingRows = DB::connection('pgsql_direct')
                ->table('localized_slugs as ls')
                ->join('locales as l', 'l.id', '=', 'ls.locale_id')
                ->where('ls.locale_id', (int) $row->locale_id)
                ->where('ls.entity_type', (string) $row->entity_type)
                ->where('ls.'.$fkColumn, $targetId)
                ->get(['ls.id', 'l.code as locale_code', 'ls.entity_type']);

            foreach ($siblingRows as $sib) {
                $target = new ProjectionTarget(
                    entityType: 'slug',
                    entityId: (int) $sib->id,
                    locale: (string) $sib->locale_code,
                    projectionKind: (string) $sib->entity_type,
                );
                $targets[$target->key()] = $target;
            }
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $row = DB::connection('pgsql_direct')
            ->table('localized_slugs as ls')
            ->join('locales as l', 'l.id', '=', 'ls.locale_id')
            ->where('ls.id', $target->entityId)
            ->first([
                'ls.id',
                'ls.locale_id',
                'l.code as locale_code',
                'ls.entity_type',
                'ls.surah_id',
                'ls.hadith_id',
                'ls.topic_id',
                'ls.person_id',
                'ls.work_id',
                'ls.commentary_id',
                'ls.slug',
                'ls.normalized_slug',
                'ls.is_current',
            ]);

        if ($row === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        $fkColumn = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[(string) $row->entity_type] ?? null;
        if ($fkColumn === null) {
            return BuiltProjection::unpublishable('unsupported_type');
        }

        $entityId = (int) $row->{$fkColumn};
        $meta = $this->statusResolver->resolve((string) $row->entity_type, $entityId);

        if ($meta['status'] === 'draft') {
            return BuiltProjection::unpublishable('draft');
        }

        $canonicalSlug = (string) $row->slug;
        $isAlias = ! (bool) $row->is_current;

        if ($isAlias) {
            $currentSlug = DB::connection('pgsql_direct')
                ->table('localized_slugs')
                ->where('locale_id', (int) $row->locale_id)
                ->where('entity_type', (string) $row->entity_type)
                ->where($fkColumn, $entityId)
                ->where('is_current', true)
                ->value('slug');

            if (is_string($currentSlug) && $currentSlug !== '') {
                $canonicalSlug = $currentSlug;
            }
        }

        return BuiltProjection::publishable([
            'slug_id' => (int) $row->id,
            'locale' => (string) $row->locale_code,
            'entity_type' => (string) $row->entity_type,
            'entity_id' => $entityId,
            'public_id' => $meta['public_id'],
            'slug' => (string) $row->slug,
            'normalized_slug' => (string) $row->normalized_slug,
            'canonical_slug' => $canonicalSlug,
            'is_alias' => $isAlias,
            'status' => $meta['status'],
        ], [
            ['source_type' => (string) $row->entity_type, 'source_id' => $entityId],
        ]);
    }
}
