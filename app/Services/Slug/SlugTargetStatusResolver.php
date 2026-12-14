<?php

declare(strict_types=1);

namespace App\Services\Slug;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SlugTargetStatusResolver
{
    /** @var array<string, string> */
    public const ENTITY_FK_COLUMNS = [
        'surah' => 'surah_id',
        'hadith' => 'hadith_id',
        'topic' => 'topic_id',
        'person' => 'person_id',
        'work' => 'work_id',
        'commentary' => 'commentary_id',
    ];

    /**
     * @return array{status: string, public_id: string}
     */
    public function resolve(string $entityType, int $entityId): array
    {
        if ($entityType === 'work') {
            $row = DB::connection('pgsql_direct')
                ->table('works')
                ->where('id', $entityId)
                ->first(['public_id', 'publication_state']);

            if ($row === null) {
                return ['status' => 'withdrawn', 'public_id' => ''];
            }

            $status = match ((string) $row->publication_state) {
                'published' => 'published',
                'withdrawn' => 'withdrawn',
                default => 'draft',
            };

            return ['status' => $status, 'public_id' => (string) $row->public_id];
        }

        if ($entityType === 'person') {
            $row = DB::connection('pgsql_direct')
                ->table('persons')
                ->where('id', $entityId)
                ->first(['public_id', 'identity_state']);

            if ($row === null) {
                return ['status' => 'withdrawn', 'public_id' => ''];
            }

            $status = match ((string) $row->identity_state) {
                'verified' => 'published',
                'withdrawn' => 'withdrawn',
                default => 'draft',
            };

            return ['status' => $status, 'public_id' => (string) $row->public_id];
        }

        $table = match ($entityType) {
            'surah' => 'quran_surahs',
            'hadith' => 'hadiths',
            'topic' => 'topics',
            'commentary' => 'commentaries',
            default => null,
        };

        if ($table !== null && Schema::connection('pgsql_direct')->hasTable($table)) {
            $row = DB::connection('pgsql_direct')->table($table)->where('id', $entityId)->first();
            if ($row === null) {
                return ['status' => 'withdrawn', 'public_id' => ''];
            }

            $rawState = (string) ($row->publication_state ?? $row->state ?? $row->status ?? 'published');
            $status = match ($rawState) {
                'published', 'verified', 'active' => 'published',
                'withdrawn', 'tombstone', 'deleted' => 'withdrawn',
                default => 'draft',
            };

            return ['status' => $status, 'public_id' => (string) ($row->public_id ?? $entityId)];
        }

        // Phase 1 pre-table fixture support for future entity types (surah/hadith/topic/commentary).
        return ['status' => 'published', 'public_id' => (string) $entityId];
    }
}
