<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class QuranSurahProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'quran_surah' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $surahIds = [];
        $conn = DB::connection('pgsql_direct');

        if (in_array($table, ['quran_surahs', 'quran_surah_names', 'quran_verses'], true)) {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $surahIds[(int) $val] = (int) $val;
                    }
                }
            }
        } elseif ($table === 'quran_verse_texts') {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            $textIds = [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $textIds[] = (int) $val;
                    }
                }
            }
            if ($textIds !== []) {
                $rows = $conn->table('quran_verse_texts as qvt')
                    ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
                    ->whereIn('qvt.id', $textIds)
                    ->pluck('qv.surah_id');
                foreach ($rows as $sid) {
                    if (is_numeric($sid)) {
                        $surahIds[(int) $sid] = (int) $sid;
                    }
                }
            }
        }

        $targets = [];
        foreach ($surahIds as $id) {
            $targets[] = new ProjectionTarget('quran_surah', $id, 'global', 'detail');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $surah = $conn->table('quran_surahs')->where('id', $target->entityId)->first();

        if ($surah === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        $names = $conn->table('quran_surah_names as qsn')
            ->join('locales as l', 'l.id', '=', 'qsn.locale_id')
            ->where('qsn.surah_id', $target->entityId)
            ->orderBy('l.code')
            ->orderBy('qsn.id')
            ->get(['l.code as locale', 'qsn.name', 'qsn.name_kind', 'qsn.locale_id']);

        $verses = $conn->table('quran_verses as qv')
            ->leftJoin('quran_verse_texts as qvt', 'qvt.verse_id', '=', 'qv.id')
            ->where('qv.surah_id', $target->entityId)
            ->orderBy('qv.verse_number')
            ->orderBy('qvt.version_id')
            ->get(['qv.id', 'qv.public_id', 'qv.verse_number', 'qvt.version_id', 'qvt.exact_text', 'qvt.checksum']);

        $dependencies = [];
        $formattedNames = [];
        foreach ($names as $n) {
            $dependencies[] = ['source_type' => 'locale', 'source_id' => (int) $n->locale_id];
            $formattedNames[] = [
                'locale' => (string) $n->locale,
                'name' => (string) $n->name,
                'kind' => (string) $n->name_kind,
            ];
        }

        $verseMap = [];
        foreach ($verses as $v) {
            $vid = (int) $v->id;
            if (! isset($verseMap[$vid])) {
                $verseMap[$vid] = [
                    'id' => $vid,
                    'public_id' => (string) $v->public_id,
                    'verse_number' => (int) $v->verse_number,
                    'texts' => [],
                ];
            }
            if ($v->version_id !== null) {
                $verseMap[$vid]['texts'][] = [
                    'version_id' => (int) $v->version_id,
                    'exact_text' => (string) $v->exact_text,
                    'checksum' => (string) $v->checksum,
                ];
            }
        }

        return BuiltProjection::publishable([
            'id' => (int) $surah->id,
            'public_id' => (string) $surah->public_id,
            'number' => (int) $surah->number,
            'canonical_verse_count' => (int) $surah->canonical_verse_count,
            'revelation_type' => $surah->revelation_type !== null ? (string) $surah->revelation_type : null,
            'names' => $formattedNames,
            'verses' => array_values($verseMap),
        ], $dependencies);
    }
}
