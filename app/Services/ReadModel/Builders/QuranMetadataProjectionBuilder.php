<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class QuranMetadataProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'quran_metadata' && $projectionKind === 'dictionary';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $metadataTables = [
            'quran_revelation_schemes',
            'quran_surah_revelations',
            'quran_verse_revelations',
            'quran_revelation_events',
            'quran_revelation_event_verses',
            'quran_surah_counts',
            'quran_mushaf_layouts',
            'quran_division_types',
            'quran_divisions',
            'quran_division_segments',
            'quran_sajdah_markers',
            'quran_corpus_statistics',
        ];

        if (! in_array($table, $metadataTables, true)) {
            return [];
        }

        // Language-independent global Qur'an metadata dictionary (entity_id=1).
        return [new ProjectionTarget('quran_metadata', 1, 'global', 'dictionary')];
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');

        $schemes = $conn->table('quran_revelation_schemes')->orderBy('id')->get(['id', 'code', 'title']);
        $surahRevelations = $conn->table('quran_surah_revelations as qsr')
            ->join('quran_surahs as qs', 'qs.id', '=', 'qsr.surah_id')
            ->join('quran_revelation_schemes as s', 's.id', '=', 'qsr.scheme_id')
            ->orderBy('s.code')
            ->orderBy('qs.number')
            ->get(['s.code as scheme_code', 'qs.number as surah_number', 'qsr.revelation_order', 'qsr.revelation_type']);

        $layouts = $conn->table('quran_mushaf_layouts')->orderBy('id')->get(['id', 'code', 'text_version_id']);
        $sajdahs = $conn->table('quran_sajdah_markers as sm')
            ->join('quran_verses as qv', 'qv.id', '=', 'sm.verse_id')
            ->join('quran_surahs as qs', 'qs.id', '=', 'qv.surah_id')
            ->orderBy('qs.number')
            ->orderBy('qv.verse_number')
            ->get(['qs.number as surah_number', 'qv.verse_number', 'sm.classification']);

        return BuiltProjection::publishable([
            'revelation_schemes' => $schemes->map(static fn (object $s): array => [
                'id' => (int) $s->id,
                'code' => (string) $s->code,
                'title' => (string) $s->title,
            ])->all(),
            'surah_revelations' => $surahRevelations->map(static fn (object $r): array => [
                'scheme' => (string) $r->scheme_code,
                'surah_number' => (int) $r->surah_number,
                'revelation_order' => $r->revelation_order !== null ? (int) $r->revelation_order : null,
                'revelation_type' => (string) $r->revelation_type,
            ])->all(),
            'layouts' => $layouts->map(static fn (object $l): array => [
                'id' => (int) $l->id,
                'code' => (string) $l->code,
                'text_version_id' => (int) $l->text_version_id,
            ])->all(),
            'sajdah_markers' => $sajdahs->map(static fn (object $m): array => [
                'surah_number' => (int) $m->surah_number,
                'verse_number' => (int) $m->verse_number,
                'classification' => $m->classification !== null ? (string) $m->classification : null,
            ])->all(),
        ], []);
    }
}
