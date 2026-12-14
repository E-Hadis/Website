<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class QuranMealProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'quran_meal' && $projectionKind === 'surah_edition';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        if ($table !== 'translation_publications') {
            return [];
        }

        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        $pubIds = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $val) {
                if (is_numeric($val)) {
                    $pubIds[] = (int) $val;
                }
            }
        }

        if ($pubIds === []) {
            return [];
        }

        $rows = DB::connection('pgsql_direct')
            ->table('translation_publications as tp')
            ->join('translation_targets as tt', 'tt.id', '=', 'tp.target_id')
            ->join('quran_verse_texts as qvt', 'qvt.id', '=', 'tt.verse_text_id')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->whereIn('tp.id', $pubIds)
            ->whereNotNull('tt.verse_text_id')
            ->get(['qv.surah_id', 'tt.edition_id']);

        /** @var array<string, ProjectionTarget> $targets */
        $targets = [];
        foreach ($rows as $r) {
            $key = $r->surah_id.':ed'.$r->edition_id;
            // Scope locale slot to 'ed{edition_id}' so updating one edition NEVER invalidates other editions or Arabic core!
            $targets[$key] = new ProjectionTarget('quran_meal', (int) $r->surah_id, 'ed'.(int) $r->edition_id, 'surah_edition');
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        if (! str_starts_with($target->locale, 'ed')) {
            return BuiltProjection::unpublishable('invalid_edition_scope');
        }
        $editionId = (int) substr($target->locale, 2);
        $conn = DB::connection('pgsql_direct');

        $edition = $conn->table('translation_editions as te')
            ->join('locales as l', 'l.id', '=', 'te.locale_id')
            ->where('te.id', $editionId)
            ->first(['te.id', 'te.title', 'te.locale_id', 'l.code as locale_code']);

        if ($edition === null) {
            return BuiltProjection::unpublishable('edition_deleted');
        }

        $rows = $conn->table('quran_translations')
            ->where('surah_id', $target->entityId)
            ->where('edition_id', $editionId)
            ->orderBy('verse_number')
            ->get(['verse_number', 'verse_text_id', 'revision_id', 'publication_version', 'text', 'content_hash']);

        return BuiltProjection::publishable([
            'surah_id' => $target->entityId,
            'edition_id' => $editionId,
            'edition_title' => (string) $edition->title,
            'locale' => (string) $edition->locale_code,
            'verses' => $rows->map(static fn (object $r): array => [
                'verse_number' => (int) $r->verse_number,
                'verse_text_id' => (int) $r->verse_text_id,
                'revision_id' => (int) $r->revision_id,
                'publication_version' => (int) $r->publication_version,
                'text' => (string) $r->text,
                'content_hash' => (string) $r->content_hash,
            ])->all(),
        ], [
            ['source_type' => 'translation_edition', 'source_id' => $editionId],
            ['source_type' => 'locale', 'source_id' => (int) $edition->locale_id],
        ]);
    }
}
