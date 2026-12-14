<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class ScriptureRelationProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return ($entityType === 'quran_verse' && $projectionKind === 'relations')
            || ($entityType === 'quran_surah' && $projectionKind === 'related_hadiths')
            || ($entityType === 'hadith' && $projectionKind === 'relations');
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $conn = DB::connection('pgsql_direct');
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        $rowIds = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $v) {
                if (is_numeric($v)) {
                    $rowIds[] = (int) $v;
                }
            }
        }

        if ($rowIds === []) {
            return [];
        }

        /** @var array<string, ProjectionTarget> $targets */
        $targets = [];

        if ($table === 'hadith_surah_relations') {
            // Surah-level link invalidates ONLY surah:related_hadiths and hadith:relations — NEVER verse:relations (§4.5.0, §12).
            foreach ($conn->table('hadith_surah_relations')->whereIn('id', $rowIds)->get(['surah_id', 'hadith_id', 'narration_id']) as $r) {
                $t = new ProjectionTarget('quran_surah', (int) $r->surah_id, 'global', 'related_hadiths');
                $targets['quran_surah:'.$r->surah_id] = $t;
                if ($r->hadith_id !== null) {
                    $targets['hadith:'.$r->hadith_id] = new ProjectionTarget('hadith', (int) $r->hadith_id, 'global', 'relations');
                }
            }
        } elseif ($table === 'hadith_verse_relations') {
            $rows = $conn->table('hadith_verse_relations as hvr')
                ->join('quran_verses as qv', 'qv.id', '=', 'hvr.verse_id')
                ->whereIn('hvr.id', $rowIds)
                ->get(['hvr.verse_id', 'qv.surah_id', 'hvr.hadith_id', 'hvr.narration_id']);

            foreach ($rows as $r) {
                $targets['quran_verse:'.$r->verse_id] = new ProjectionTarget('quran_verse', (int) $r->verse_id, 'global', 'relations');
                $targets['quran_surah:'.$r->surah_id] = new ProjectionTarget('quran_surah', (int) $r->surah_id, 'global', 'related_hadiths');
                if ($r->hadith_id !== null) {
                    $targets['hadith:'.$r->hadith_id] = new ProjectionTarget('hadith', (int) $r->hadith_id, 'global', 'relations');
                }
            }

            // Also capture OLD/NEW FK refs when a relation is moved or deleted (§6.4.1 / TASK-0402).
            foreach (['affected_old_refs', 'affected_new_refs'] as $refKey) {
                $refs = $event->payload[$refKey] ?? [];
                if (! is_array($refs)) {
                    continue;
                }
                foreach ($refs as $ref) {
                    if (! is_array($ref)) {
                        continue;
                    }
                    if (isset($ref['verse_id']) && is_numeric($ref['verse_id'])) {
                        $vid = (int) $ref['verse_id'];
                        $targets['quran_verse:'.$vid] = new ProjectionTarget('quran_verse', $vid, 'global', 'relations');
                        $sid = $conn->table('quran_verses')->where('id', $vid)->value('surah_id');
                        if (is_numeric($sid)) {
                            $targets['quran_surah:'.$sid] = new ProjectionTarget('quran_surah', (int) $sid, 'global', 'related_hadiths');
                        }
                    }
                    if (isset($ref['hadith_id']) && is_numeric($ref['hadith_id'])) {
                        $hid = (int) $ref['hadith_id'];
                        $targets['hadith:'.$hid] = new ProjectionTarget('hadith', $hid, 'global', 'relations');
                    }
                }
            }
        } elseif ($table === 'verse_relations') {
            foreach ($conn->table('verse_relations')->whereIn('id', $rowIds)->get(['from_verse_id', 'to_verse_id']) as $r) {
                $targets['quran_verse:'.$r->from_verse_id] = new ProjectionTarget('quran_verse', (int) $r->from_verse_id, 'global', 'relations');
                $targets['quran_verse:'.$r->to_verse_id] = new ProjectionTarget('quran_verse', (int) $r->to_verse_id, 'global', 'relations');
            }
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');

        if ($target->entityType === 'quran_verse' && $target->projectionKind === 'relations') {
            $hadithLinks = $conn->table('hadith_verse_relations as hvr')
                ->join('scripture_relation_types as srt', 'srt.id', '=', 'hvr.relation_type_id')
                ->where('hvr.verse_id', $target->entityId)
                ->orderBy('hvr.id')
                ->limit(100)
                ->get(['hvr.id', 'hvr.hadith_id', 'hvr.narration_id', 'srt.code as type', 'hvr.review_state']);

            $verseLinks = $conn->table('verse_relations as vr')
                ->join('scripture_relation_types as srt', 'srt.id', '=', 'vr.relation_type_id')
                ->where('vr.from_verse_id', $target->entityId)
                ->orWhere('vr.to_verse_id', $target->entityId)
                ->orderBy('vr.id')
                ->limit(100)
                ->get(['vr.id', 'vr.from_verse_id', 'vr.to_verse_id', 'srt.code as type', 'vr.review_state']);

            $dependencies = [];
            foreach ($hadithLinks as $r) {
                $dependencies[] = ['source_type' => 'scripture_relation', 'source_id' => (int) $r->id];
            }
            foreach ($verseLinks as $r) {
                $dependencies[] = ['source_type' => 'scripture_relation', 'source_id' => (int) $r->id];
            }

            return BuiltProjection::publishable([
                'verse_id' => $target->entityId,
                'direct_hadiths' => $hadithLinks->map(static fn (object $r): array => [
                    'relation_id' => (int) $r->id,
                    'hadith_id' => $r->hadith_id !== null ? (int) $r->hadith_id : null,
                    'narration_id' => $r->narration_id !== null ? (int) $r->narration_id : null,
                    'type' => (string) $r->type,
                    'review_state' => (string) $r->review_state,
                ])->all(),
                'verse_relations' => $verseLinks->map(static fn (object $r): array => [
                    'relation_id' => (int) $r->id,
                    'from_verse_id' => (int) $r->from_verse_id,
                    'to_verse_id' => (int) $r->to_verse_id,
                    'type' => (string) $r->type,
                    'review_state' => (string) $r->review_state,
                ])->all(),
            ], $dependencies);
        }

        if ($target->entityType === 'quran_surah' && $target->projectionKind === 'related_hadiths') {
            $directSurah = $conn->table('hadith_surah_relations as hsr')
                ->join('scripture_relation_types as srt', 'srt.id', '=', 'hsr.relation_type_id')
                ->where('hsr.surah_id', $target->entityId)
                ->orderBy('hsr.id')
                ->limit(100)
                ->get(['hsr.id', 'hsr.hadith_id', 'hsr.narration_id', 'srt.code as type', 'hsr.review_state']);

            $fromVerses = $conn->table('hadith_verse_relations as hvr')
                ->join('quran_verses as qv', 'qv.id', '=', 'hvr.verse_id')
                ->join('scripture_relation_types as srt', 'srt.id', '=', 'hvr.relation_type_id')
                ->where('qv.surah_id', $target->entityId)
                ->orderBy('hvr.id')
                ->limit(100)
                ->get(['hvr.id', 'hvr.verse_id', 'qv.verse_number', 'hvr.hadith_id', 'hvr.narration_id', 'srt.code as type', 'hvr.review_state']);

            // Direct surah links and from_verses links MUST remain strictly separated (§4.5.0).
            return BuiltProjection::publishable([
                'surah_id' => $target->entityId,
                'direct_surah' => $directSurah->map(static fn (object $r): array => [
                    'relation_id' => (int) $r->id,
                    'hadith_id' => $r->hadith_id !== null ? (int) $r->hadith_id : null,
                    'narration_id' => $r->narration_id !== null ? (int) $r->narration_id : null,
                    'type' => (string) $r->type,
                    'review_state' => (string) $r->review_state,
                ])->all(),
                'from_verses' => $fromVerses->map(static fn (object $r): array => [
                    'relation_id' => (int) $r->id,
                    'verse_id' => (int) $r->verse_id,
                    'verse_number' => (int) $r->verse_number,
                    'hadith_id' => $r->hadith_id !== null ? (int) $r->hadith_id : null,
                    'narration_id' => $r->narration_id !== null ? (int) $r->narration_id : null,
                    'type' => (string) $r->type,
                    'review_state' => (string) $r->review_state,
                ])->all(),
            ], []);
        }

        // hadith:relations
        $surahLinks = $conn->table('hadith_surah_relations as hsr')
            ->join('scripture_relation_types as srt', 'srt.id', '=', 'hsr.relation_type_id')
            ->where('hsr.hadith_id', $target->entityId)
            ->orderBy('hsr.id')
            ->get(['hsr.id', 'hsr.surah_id', 'srt.code as type', 'hsr.review_state']);

        $verseLinks = $conn->table('hadith_verse_relations as hvr')
            ->join('scripture_relation_types as srt', 'srt.id', '=', 'hvr.relation_type_id')
            ->where('hvr.hadith_id', $target->entityId)
            ->orderBy('hvr.id')
            ->get(['hvr.id', 'hvr.verse_id', 'srt.code as type', 'hvr.review_state']);

        return BuiltProjection::publishable([
            'hadith_id' => $target->entityId,
            'surah_relations' => $surahLinks->map(static fn (object $r): array => [
                'relation_id' => (int) $r->id,
                'surah_id' => (int) $r->surah_id,
                'type' => (string) $r->type,
                'review_state' => (string) $r->review_state,
            ])->all(),
            'verse_relations' => $verseLinks->map(static fn (object $r): array => [
                'relation_id' => (int) $r->id,
                'verse_id' => (int) $r->verse_id,
                'type' => (string) $r->type,
                'review_state' => (string) $r->review_state,
            ])->all(),
        ], []);
    }
}
