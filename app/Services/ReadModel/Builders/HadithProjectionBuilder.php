<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class HadithProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'hadith' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $hadithIds = [];

        if (in_array($table, ['hadiths', 'hadith_group_members'], true)) {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $hadithIds[(int) $val] = (int) $val;
                    }
                }
            }
        } elseif ($table === 'hadith_relations') {
            // Bidirectional invalidation: both from_hadith_id and to_hadith_id must rebuild (§6.4.1).
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $hadithIds[(int) $val] = (int) $val;
                    }
                }
            }
            foreach (['affected_new_refs', 'affected_old_refs'] as $refKey) {
                $refs = $event->payload[$refKey] ?? [];
                if (! is_array($refs)) {
                    continue;
                }
                foreach ($refs as $ref) {
                    if (! is_array($ref)) {
                        continue;
                    }
                    foreach (['from_hadith_id', 'to_hadith_id'] as $col) {
                        if (isset($ref[$col]) && is_numeric($ref[$col])) {
                            $hadithIds[(int) $ref[$col]] = (int) $ref[$col];
                        }
                    }
                }
            }

            // Fallback: if trigger captured only from_hadith_id in entity_ids, also resolve linked to_hadith_ids.
            if ($hadithIds !== []) {
                $linked = DB::connection('pgsql_direct')
                    ->table('hadith_relations')
                    ->whereIn('from_hadith_id', array_values($hadithIds))
                    ->pluck('to_hadith_id');
                foreach ($linked as $toId) {
                    if (is_numeric($toId)) {
                        $hadithIds[(int) $toId] = (int) $toId;
                    }
                }
            }
        }

        $targets = [];
        foreach ($hadithIds as $id) {
            $targets[] = new ProjectionTarget('hadith', $id, 'global', 'detail');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $hadith = $conn->table('hadiths')->where('id', $target->entityId)->first();

        if ($hadith === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $hadith->state !== 'published') {
            return BuiltProjection::unpublishable('state:'.(string) $hadith->state);
        }

        $preferredText = null;
        if ($hadith->preferred_text_id !== null) {
            $pt = $conn->table('hadith_texts')->where('id', $hadith->preferred_text_id)->first();
            if ($pt !== null) {
                $preferredText = [
                    'id' => (int) $pt->id,
                    'original_text' => (string) $pt->original_text,
                    'sha256' => (string) $pt->sha256,
                ];
            }
        }

        $members = $conn->table('hadith_group_members as hgm')
            ->join('hadith_narrations as hn', 'hn.id', '=', 'hgm.narration_id')
            ->where('hgm.hadith_id', $target->entityId)
            ->orderBy('hgm.id')
            ->get(['hn.id', 'hn.public_id', 'hn.source_entry_key', 'hgm.relation_type', 'hgm.review_state']);

        $relations = $conn->table('hadith_relations')
            ->where('from_hadith_id', $target->entityId)
            ->orWhere('to_hadith_id', $target->entityId)
            ->orderBy('id')
            ->get(['id', 'from_hadith_id', 'to_hadith_id', 'relation_type', 'review_state']);

        $payload = [
            'id' => (int) $hadith->id,
            'public_id' => (string) $hadith->public_id,
            'global_number' => (string) $hadith->global_number,
            'completeness' => (string) $hadith->completeness,
            'preferred_text' => $preferredText,
            'narrations' => $members->map(static fn (object $m): array => [
                'id' => (int) $m->id,
                'public_id' => (string) $m->public_id,
                'source_entry_key' => (string) $m->source_entry_key,
                'relation_type' => (string) $m->relation_type,
                'review_state' => (string) $m->review_state,
            ])->all(),
            'relations' => $relations->map(static fn (object $r): array => [
                'id' => (int) $r->id,
                'from_hadith_id' => (int) $r->from_hadith_id,
                'to_hadith_id' => (int) $r->to_hadith_id,
                'relation_type' => (string) $r->relation_type,
                'review_state' => (string) $r->review_state,
            ])->all(),
        ];

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return BuiltProjection::publishable($body, []);
    }
}
