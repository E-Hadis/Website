<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Models\Work;
use App\Models\WorkEdition;
use App\Services\ContributorService;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class WorkProjectionBuilder implements ProjectionBuilderInterface
{
    public function __construct(
        private readonly ContributorService $contributors,
    ) {}

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'work' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $workIds = [];

        if (in_array($table, ['works', 'work_titles', 'work_editions', 'work_authors'], true)) {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $workIds[(int) $val] = (int) $val;
                    }
                }
            }
        } elseif ($table === 'edition_contributors') {
            $editionIds = [];
            foreach (['affected_new_refs', 'affected_old_refs'] as $refKey) {
                $refs = $event->payload[$refKey] ?? [];
                if (! is_array($refs)) {
                    continue;
                }
                foreach ($refs as $ref) {
                    if (is_array($ref) && isset($ref['edition_id']) && is_numeric($ref['edition_id'])) {
                        $editionIds[(int) $ref['edition_id']] = (int) $ref['edition_id'];
                    }
                }
            }

            if ($editionIds !== []) {
                $rows = DB::connection('pgsql_direct')
                    ->table('work_editions')
                    ->whereIn('id', array_values($editionIds))
                    ->pluck('work_id');

                foreach ($rows as $workId) {
                    $workIds[(int) $workId] = (int) $workId;
                }
            }
        }

        $targets = [];
        foreach ($workIds as $workId) {
            $targets[] = new ProjectionTarget('work', $workId, 'global', 'detail');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $work = Work::query()->where('id', $target->entityId)->first();
        if ($work === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ($work->publication_state !== 'published') {
            return BuiltProjection::unpublishable('publication_state:'.$work->publication_state);
        }

        $titles = DB::connection('pgsql_direct')
            ->table('work_titles as wt')
            ->leftJoin('locales as l', 'l.id', '=', 'wt.locale_id')
            ->where('wt.work_id', $work->id)
            ->orderBy('wt.id')
            ->get(['wt.id', 'wt.title', 'wt.title_type', 'l.code as locale_code']);

        $editions = WorkEdition::query()
            ->where('work_id', $work->id)
            ->where('state', 'published')
            ->orderBy('id')
            ->get();

        $credits = $this->contributors->resolveCredits($work);
        $dependencies = [];

        foreach ($credits['work_credits'] as $credit) {
            $dependencies[] = ['source_type' => 'person', 'source_id' => $credit['person_id']];
        }

        $formattedEditions = [];
        foreach ($editions as $edition) {
            $editionCredits = $this->contributors->resolveCredits($work, $edition)['edition_credits'];
            foreach ($editionCredits as $ec) {
                $dependencies[] = ['source_type' => 'person', 'source_id' => $ec['person_id']];
            }

            $formattedEditions[] = [
                'id' => $edition->id,
                'public_id' => $edition->public_id,
                'edition_label' => $edition->edition_label,
                'publisher' => $edition->publisher,
                'publication_year' => $edition->publication_year,
                'contributors' => $editionCredits,
            ];
        }

        $formattedTitles = [];
        foreach ($titles as $title) {
            $formattedTitles[] = [
                'id' => (int) $title->id,
                'title' => (string) $title->title,
                'title_type' => (string) $title->title_type,
                'locale' => $title->locale_code !== null ? (string) $title->locale_code : null,
            ];
        }

        return BuiltProjection::publishable([
            'id' => $work->id,
            'public_id' => $work->public_id,
            'original_title' => $work->original_title,
            'work_type' => $work->work_type,
            'titles' => $formattedTitles,
            'work_credits' => $credits['work_credits'],
            'editions' => $formattedEditions,
        ], $dependencies);
    }
}
