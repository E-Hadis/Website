<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class QuranTransliterationBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'quran_transliteration' && $projectionKind === 'surah_scheme';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        if ($table !== 'quran_transliterations') {
            return [];
        }

        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        $rowIds = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $val) {
                if (is_numeric($val)) {
                    $rowIds[] = (int) $val;
                }
            }
        }

        if ($rowIds === []) {
            return [];
        }

        $rows = DB::connection('pgsql_direct')
            ->table('quran_transliterations as qt')
            ->join('quran_verse_texts as qvt', 'qvt.id', '=', 'qt.verse_text_id')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->whereIn('qt.id', $rowIds)
            ->get(['qv.surah_id', 'qt.scheme_id']);

        /** @var array<string, ProjectionTarget> $targets */
        $targets = [];
        foreach ($rows as $r) {
            $key = $r->surah_id.':sch'.$r->scheme_id;
            $targets[$key] = new ProjectionTarget('quran_transliteration', (int) $r->surah_id, 'sch'.(int) $r->scheme_id, 'surah_scheme');
        }

        return array_values($targets);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        if (! str_starts_with($target->locale, 'sch')) {
            return BuiltProjection::unpublishable('invalid_scheme_scope');
        }
        $schemeId = (int) substr($target->locale, 3);
        $conn = DB::connection('pgsql_direct');

        $scheme = $conn->table('transliteration_schemes as ts')
            ->join('locales as l', 'l.id', '=', 'ts.locale_id')
            ->where('ts.id', $schemeId)
            ->first(['ts.id', 'ts.code', 'ts.script_code', 'ts.rules_version', 'l.code as locale_code']);

        if ($scheme === null) {
            return BuiltProjection::unpublishable('scheme_deleted');
        }

        $verses = $conn->table('quran_transliterations as qt')
            ->join('quran_verse_texts as qvt', 'qvt.id', '=', 'qt.verse_text_id')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->where('qv.surah_id', $target->entityId)
            ->where('qt.scheme_id', $schemeId)
            ->where('qt.review_state', 'verified')
            ->orderBy('qv.verse_number')
            ->orderByDesc('qt.revision')
            ->get(['qv.verse_number', 'qt.verse_text_id', 'qt.text', 'qt.revision']);

        $deduped = [];
        foreach ($verses as $v) {
            $vn = (int) $v->verse_number;
            if (! isset($deduped[$vn])) {
                $deduped[$vn] = [
                    'verse_number' => $vn,
                    'verse_text_id' => (int) $v->verse_text_id,
                    'text' => (string) $v->text,
                    'revision' => (int) $v->revision,
                ];
            }
        }

        return BuiltProjection::publishable([
            'surah_id' => $target->entityId,
            'scheme_id' => $schemeId,
            'scheme_code' => (string) $scheme->code,
            'locale' => (string) $scheme->locale_code,
            'script' => (string) $scheme->script_code,
            'verses' => array_values($deduped),
        ], [
            ['source_type' => 'transliteration_scheme', 'source_id' => $schemeId],
        ]);
    }
}
