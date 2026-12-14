<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class NarrationDetailBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'narration' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $conn = DB::connection('pgsql_direct');
        $narrationIds = [];

        if (in_array($table, ['hadith_narrations', 'narration_texts', 'hadith_references'], true)) {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $v) {
                    if (is_numeric($v)) {
                        $narrationIds[(int) $v] = (int) $v;
                    }
                }
            }
        } elseif ($table === 'scholarly_notes') {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            $noteIds = [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $v) {
                    if (is_numeric($v)) {
                        $noteIds[] = (int) $v;
                    }
                }
            }
            if ($noteIds !== []) {
                foreach ($conn->table('scholarly_notes')->whereIn('id', $noteIds)->whereNotNull('narration_id')->pluck('narration_id') as $nid) {
                    if (is_numeric($nid)) {
                        $narrationIds[(int) $nid] = (int) $nid;
                    }
                }
            }
        }

        $targets = [];
        foreach ($narrationIds as $id) {
            $targets[] = new ProjectionTarget('narration', $id, 'global', 'detail');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $narration = $conn->table('hadith_narrations')->where('id', $target->entityId)->first();

        if ($narration === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $narration->state !== 'published') {
            return BuiltProjection::unpublishable('state:'.(string) $narration->state);
        }

        $texts = $conn->table('narration_texts as nt')
            ->join('hadith_texts as ht', 'ht.id', '=', 'nt.text_id')
            ->where('nt.narration_id', $target->entityId)
            ->orderBy('nt.ordinal')
            ->orderBy('nt.id')
            ->get(['nt.id', 'nt.role', 'nt.ordinal', 'nt.source_offsets', 'nt.offset_convention', 'ht.original_text', 'ht.sha256']);

        $refs = $conn->table('hadith_references')
            ->where('narration_id', $target->entityId)
            ->orderBy('id')
            ->get(['numbering_scheme_id', 'reference_text', 'volume', 'page', 'bab']);

        $gradings = $conn->table('hadith_gradings as hg')
            ->join('grade_terms as gt', 'gt.id', '=', 'hg.grade_term_id')
            ->where('hg.narration_id', $target->entityId)
            ->orderBy('hg.id')
            ->get(['hg.id', 'hg.scholar_id', 'gt.code as grade_code', 'hg.original_statement', 'hg.citation_id', 'hg.review_state']);

        // Only verified scholarly notes may enter public read models (draft notes NEVER leak — §6.4.1 / TASK-0309).
        $notes = $conn->table('scholarly_notes')
            ->where('narration_id', $target->entityId)
            ->where('review_state', 'verified')
            ->orderBy('id')
            ->get(['id', 'public_id', 'kind', 'original_text', 'author_id', 'citation_id']);

        $dependencies = [];
        if (isset($narration->edition_id)) {
            $dependencies[] = ['source_type' => 'work_edition', 'source_id' => (int) $narration->edition_id];
        }

        return BuiltProjection::publishable([
            'id' => (int) $narration->id,
            'public_id' => (string) $narration->public_id,
            'edition_id' => isset($narration->edition_id) ? (int) $narration->edition_id : null,
            'citation_id' => isset($narration->citation_id) ? (int) $narration->citation_id : null,
            'source_entry_key' => (string) $narration->source_entry_key,
            'grading_status' => $gradings->isEmpty() ? 'unknown' : 'known',
            'texts' => $texts->map(static fn (object $t): array => [
                'id' => (int) $t->id,
                'role' => (string) $t->role,
                'ordinal' => (int) $t->ordinal,
                'original_text' => (string) $t->original_text,
                'source_offsets' => $t->source_offsets,
                'offset_convention' => $t->offset_convention !== null ? (string) $t->offset_convention : null,
                'sha256' => (string) $t->sha256,
            ])->all(),
            'references' => $refs->map(static fn (object $r): array => [
                'numbering_scheme_id' => (int) $r->numbering_scheme_id,
                'reference_text' => (string) $r->reference_text,
                'volume' => $r->volume !== null ? (string) $r->volume : null,
                'page' => $r->page !== null ? (string) $r->page : null,
                'bab' => $r->bab !== null ? (string) $r->bab : null,
            ])->all(),
            'gradings' => $gradings->map(static fn (object $g): array => [
                'id' => (int) $g->id,
                'scholar_id' => $g->scholar_id !== null ? (int) $g->scholar_id : null,
                'grade_code' => (string) $g->grade_code,
                'original_statement' => $g->original_statement !== null ? (string) $g->original_statement : null,
                'review_state' => (string) $g->review_state,
            ])->all(),
            'scholarly_notes' => $notes->map(static fn (object $n): array => [
                'id' => (int) $n->id,
                'public_id' => (string) $n->public_id,
                'kind' => (string) $n->kind,
                'original_text' => (string) $n->original_text,
            ])->all(),
        ], $dependencies);
    }
}
