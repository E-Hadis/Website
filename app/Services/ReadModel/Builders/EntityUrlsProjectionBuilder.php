<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use App\Services\Slug\RouteDictionary;
use App\Services\Slug\SlugTargetStatusResolver;
use Illuminate\Support\Facades\DB;

final class EntityUrlsProjectionBuilder implements ProjectionBuilderInterface
{
    public function __construct(
        private readonly SlugTargetStatusResolver $statusResolver,
        private readonly RouteDictionary $dictionary,
    ) {}

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $projectionKind === 'urls' && array_key_exists($entityType, SlugTargetStatusResolver::ENTITY_FK_COLUMNS);
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $targets = [];

        if ($table === 'localized_slugs') {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            $slugIds = is_array($rawIds) ? array_values(array_filter(array_map(
                static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0,
                $rawIds
            ))) : [];

            if ($slugIds !== []) {
                $rows = DB::connection('pgsql_direct')
                    ->table('localized_slugs')
                    ->whereIn('id', $slugIds)
                    ->get(['entity_type', 'surah_id', 'hadith_id', 'topic_id', 'person_id', 'work_id', 'commentary_id']);

                foreach ($rows as $row) {
                    $fk = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[(string) $row->entity_type] ?? null;
                    if ($fk !== null && $row->{$fk} !== null) {
                        $t = new ProjectionTarget((string) $row->entity_type, (int) $row->{$fk}, 'global', 'urls');
                        $targets[$t->key()] = $t;
                    }
                }
            }
        } elseif ($table === 'works' || $table === 'persons') {
            $type = $table === 'works' ? 'work' : 'person';
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $t = new ProjectionTarget($type, (int) $id, 'global', 'urls');
                        $targets[$t->key()] = $t;
                    }
                }
            }
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $fkColumn = SlugTargetStatusResolver::ENTITY_FK_COLUMNS[$target->entityType] ?? null;
        if ($fkColumn === null) {
            return BuiltProjection::unpublishable('unsupported_type');
        }

        $meta = $this->statusResolver->resolve($target->entityType, $target->entityId);
        if ($meta['status'] !== 'published') {
            return BuiltProjection::unpublishable('status:'.$meta['status']);
        }

        $rows = DB::connection('pgsql_direct')
            ->table('localized_slugs as ls')
            ->join('locales as l', 'l.id', '=', 'ls.locale_id')
            ->where('ls.entity_type', $target->entityType)
            ->where('ls.'.$fkColumn, $target->entityId)
            ->where('ls.is_current', true)
            ->orderBy('l.code')
            ->get(['l.code as locale_code', 'ls.slug', 'ls.normalized_slug']);

        $urls = [];
        foreach ($rows as $row) {
            $loc = (string) $row->locale_code;
            $seg = $this->dictionary->segmentFor($loc, $target->entityType);
            $slug = (string) $row->slug;
            $urls[$loc] = [
                'slug' => $slug,
                'normalized_slug' => (string) $row->normalized_slug,
                'path' => '/'.$loc.'/'.$seg.'/'.rawurlencode($slug),
            ];
        }

        return BuiltProjection::publishable([
            'entity_type' => $target->entityType,
            'entity_id' => $target->entityId,
            'public_id' => $meta['public_id'],
            'status' => $meta['status'],
            'urls' => $urls,
        ], [
            ['source_type' => $target->entityType, 'source_id' => $target->entityId],
        ]);
    }
}
