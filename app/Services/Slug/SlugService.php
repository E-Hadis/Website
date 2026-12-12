<?php

declare(strict_types=1);

namespace App\Services\Slug;

use App\Models\Locale;
use App\Models\LocalizedRouteSegment;
use App\Models\LocalizedSlug;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class SlugService
{
    private const ENTITY_FK_COLUMNS = [
        'surah' => 'surah_id',
        'hadith' => 'hadith_id',
        'topic' => 'topic_id',
        'person' => 'person_id',
        'work' => 'work_id',
        'commentary' => 'commentary_id',
    ];

    public function __construct(
        private readonly SlugNormalizer $normalizer,
        private readonly ReadModelStore $store,
    ) {}

    public function assignCurrent(
        string $localeCode,
        string $entityType,
        int $entityId,
        string $desiredSlug,
        ?string $publicId = null,
    ): LocalizedSlug {
        $fkColumn = self::ENTITY_FK_COLUMNS[$entityType] ?? null;
        if ($fkColumn === null) {
            throw new InvalidSlugException("Unsupported slug entity type [{$entityType}].");
        }

        $locale = Locale::query()->where('code', strtolower(trim($localeCode)))->firstOrFail();
        $baseNormalized = $this->normalizer->normalize($desiredSlug, $locale->code);

        $reservedFromDb = LocalizedRouteSegment::query()
            ->where('locale_id', $locale->id)
            ->pluck('normalized_segment')
            ->all();

        if ($this->normalizer->isReserved($baseNormalized, $reservedFromDb)) {
            throw new InvalidSlugException("Slug '{$baseNormalized}' is reserved and cannot be assigned.");
        }

        $displayBase = $this->normalizer->formatDisplaySlug($desiredSlug, $locale->code);
        $suffixTag = $this->deterministicSuffix($entityId, $publicId);

        return DB::connection('pgsql')->transaction(function () use ($locale, $entityType, $fkColumn, $entityId, $displayBase, $baseNormalized, $suffixTag): LocalizedSlug {
            /** @var LocalizedSlug|null $existingCurrent */
            $existingCurrent = LocalizedSlug::query()
                ->where('locale_id', $locale->id)
                ->where('entity_type', $entityType)
                ->where($fkColumn, $entityId)
                ->where('is_current', true)
                ->first();

            if ($existingCurrent !== null && $existingCurrent->normalized_slug === $baseNormalized) {
                return $existingCurrent;
            }

            if ($existingCurrent !== null) {
                LocalizedSlug::query()
                    ->where('id', $existingCurrent->id)
                    ->update([
                        'is_current' => false,
                        'retired_at' => now(),
                    ]);
            }

            $candidates = [$baseNormalized];
            $displayCandidates = [$displayBase];

            $candidates[] = $baseNormalized.'-'.$suffixTag;
            $displayCandidates[] = $displayBase.'-'.$suffixTag;

            for ($attempt = 2; $attempt <= 10; $attempt++) {
                $candidates[] = $baseNormalized.'-'.$suffixTag.'-'.$attempt;
                $displayCandidates[] = $displayBase.'-'.$suffixTag.'-'.$attempt;
            }

            foreach ($candidates as $index => $candidateNorm) {
                $candidateDisplay = $displayCandidates[$index];

                // Reactivate if this exact alias was previously retired by the SAME entity.
                /** @var LocalizedSlug|null $sameEntityAlias */
                $sameEntityAlias = LocalizedSlug::query()
                    ->where('locale_id', $locale->id)
                    ->where('entity_type', $entityType)
                    ->where('normalized_slug', $candidateNorm)
                    ->where($fkColumn, $entityId)
                    ->first();

                if ($sameEntityAlias !== null) {
                    LocalizedSlug::query()
                        ->where('id', $sameEntityAlias->id)
                        ->update([
                            'slug' => $candidateDisplay,
                            'is_current' => true,
                            'retired_at' => null,
                        ]);

                    $this->store->invalidateNegativeCache('slug_'.$locale->code, $candidateNorm);

                    return LocalizedSlug::query()->findOrFail($sameEntityAlias->id);
                }

                $conn = DB::connection('pgsql');
                $conn->statement('SAVEPOINT slug_insert_sp');

                try {
                    /** @var LocalizedSlug $created */
                    $created = LocalizedSlug::query()->create([
                        'locale_id' => $locale->id,
                        'entity_type' => $entityType,
                        $fkColumn => $entityId,
                        'slug' => $candidateDisplay,
                        'normalized_slug' => $candidateNorm,
                        'is_current' => true,
                        'retired_at' => null,
                    ]);

                    $conn->statement('RELEASE SAVEPOINT slug_insert_sp');

                    // Targeted invalidation on any prior 404 negative cache for this slug.
                    $negKey = CacheKey::slugNegative($locale->code, $entityType, $candidateNorm);
                    Redis::connection('cache')->command('del', [[$negKey]]);

                    return $created;
                } catch (QueryException $e) {
                    $conn->statement('ROLLBACK TO SAVEPOINT slug_insert_sp');
                    $conn->statement('RELEASE SAVEPOINT slug_insert_sp');

                    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                    if ($sqlState !== '23505') {
                        throw $e;
                    }
                }
            }

            throw new InvalidSlugException("Exhausted slug collision candidates for [{$entityType}:{$entityId}].");
        });
    }

    private function deterministicSuffix(int $entityId, ?string $publicId): string
    {
        if (is_string($publicId) && $publicId !== '') {
            $clean = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $publicId) ?? '');
            if (strlen($clean) >= 8) {
                return 'ehd-'.substr($clean, 0, 8);
            }
        }

        return 'ehd-'.str_pad((string) $entityId, 10, '0', STR_PAD_LEFT);
    }
}
