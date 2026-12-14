<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Support\Facades\DB;

final class PreloadService
{
    /** @var list<string> */
    public const CRITICAL_ENTITY_TYPES = [
        'dictionary',
        'quran_metadata',
        'quran_surah',
        'quran_meal',
        'quran_transliteration',
        'edition_catalog',
    ];

    /** @var list<string> */
    public const POPULAR_ENTITY_TYPES = [
        'hadith',
        'narration',
        'person',
        'work',
        'topic',
        'quran_audio',
        'quran_verse',
    ];

    public function __construct(
        private readonly ReadModelStore $store,
    ) {}

    /**
     * Cold-start / maintenance-only preload from durable read_model_snapshots (ZERO canonical table JOINs — §6.4.1).
     * Never blindly loads 715K x 100 locale combinations into RAM.
     *
     * @return array{tier: string, scanned: int, warmed: int, tombstones: int, skipped: int}
     */
    public function warmTier(string $tier = 'critical', int $limit = 500): array
    {
        $types = match ($tier) {
            'critical' => self::CRITICAL_ENTITY_TYPES,
            'popular' => self::POPULAR_ENTITY_TYPES,
            default => array_merge(self::CRITICAL_ENTITY_TYPES, self::POPULAR_ENTITY_TYPES),
        };

        $heads = DB::connection('pgsql_direct')
            ->table('read_model_heads')
            ->whereIn('entity_type', $types)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get(['entity_type', 'entity_id', 'locale', 'projection_kind']);

        $warmed = 0;
        $tombstones = 0;
        $skipped = 0;

        foreach ($heads as $h) {
            $res = $this->store->getPreSerialized(
                (string) $h->entity_type,
                (int) $h->entity_id,
                (string) $h->locale,
                (string) $h->projection_kind,
            );

            if ($res->status === 'HIT') {
                $warmed++;
            } elseif ($res->status === 'TOMBSTONE') {
                $tombstones++;
            } else {
                $skipped++;
            }
        }

        return [
            'tier' => $tier,
            'scanned' => $heads->count(),
            'warmed' => $warmed,
            'tombstones' => $tombstones,
            'skipped' => $skipped,
        ];
    }
}
