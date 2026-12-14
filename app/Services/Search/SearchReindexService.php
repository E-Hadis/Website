<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

final class SearchReindexService
{
    public function __construct(
        private readonly TypesenseClient $client,
        private readonly TypesenseSchemaManager $schemaManager,
        private readonly TypesenseIndexer $indexer,
        private readonly SearchDocumentBuilder $docBuilder,
    ) {}

    /**
     * Zero-downtime generation reindex with per-line JSONL verification, watermark recording,
     * atomic alias switch, and automatic Redis generation key update (no FLUSHALL — §7.2, TASK-0505).
     *
     * @param  list<array<string, mixed>>|null  $explicitDocuments  Optional explicit document list (for controlled tests/batches)
     * @return array{family: string, locale: string, generation: int, collection: string, alias: string, doc_count: int, watermark: int}
     */
    public function reindex(string $family = 'library_search', string $locale = 'ar', ?array $explicitDocuments = null): array
    {
        $locale = strtolower(trim($locale));
        $conn = DB::connection('pgsql_direct');

        $startWatermark = (int) ($conn->table('outbox_events')->max('id') ?? 0);
        $maxGen = (int) ($conn->table('search_index_state')
            ->where('index_family', $family)
            ->where('locale_code', $locale)
            ->max('generation') ?? 0);

        $newGen = $maxGen + 1;
        $alias = $this->schemaManager->aliasName($family, $locale);
        $collection = $this->schemaManager->collectionName($family, $locale, $newGen);

        $stateId = (int) $conn->table('search_index_state')->insertGetId([
            'index_family' => $family,
            'locale_code' => $locale,
            'generation' => $newGen,
            'collection_name' => $collection,
            'alias_name' => $alias,
            'outbox_watermark' => $startWatermark,
            'status' => 'building',
            'doc_count' => 0,
        ]);

        // 1. Create new generation collection without touching active alias.
        $this->client->createCollection($this->schemaManager->schemaFor($family, $locale, $newGen));

        // 2. Collect or stream documents in keyset chunks.
        $docs = $explicitDocuments ?? $this->collectCanonicalDocuments($locale);

        $totalSucceeded = 0;
        foreach (array_chunk($docs, 500) as $chunk) {
            $importRes = $this->indexer->importDocuments($collection, $chunk);
            if ($importRes['failed'] > 0) {
                // Hard gate: NEVER switch alias when any JSONL line fails (§7.2).
                $conn->table('search_index_state')->where('id', $stateId)->update(['status' => 'retired']);
                throw new RuntimeException(
                    "Reindex aborted for [{$collection}]: {$importRes['failed']} failed document(s). First error: ".($importRes['errors'][0]['error'] ?? 'unknown')
                );
            }
            $totalSucceeded += $importRes['succeeded'];
        }

        // 3. Atomic Typesense alias switch + DB state transition (previous active -> standby, NOT deleted).
        $this->client->upsertAlias($alias, $collection);

        $conn->transaction(function () use ($conn, $family, $locale, $stateId, $totalSucceeded): void {
            $conn->table('search_index_state')
                ->where('index_family', $family)
                ->where('locale_code', $locale)
                ->where('status', 'active')
                ->update(['status' => 'standby']);

            $conn->table('search_index_state')
                ->where('id', $stateId)
                ->update([
                    'status' => 'active',
                    'doc_count' => $totalSucceeded,
                    'activated_at' => now(),
                ]);
        });

        $this->updateRedisGenerationPointer($family, $locale, $newGen);

        return [
            'family' => $family,
            'locale' => $locale,
            'generation' => $newGen,
            'collection' => $collection,
            'alias' => $alias,
            'doc_count' => $totalSucceeded,
            'watermark' => $startWatermark,
        ];
    }

    /**
     * Instant zero-downtime rollback to the previous standby generation (§7.2, TASK-0505).
     *
     * @return array{family: string, locale: string, rolled_back_to_generation: int, collection: string}
     */
    public function rollback(string $family = 'library_search', string $locale = 'ar'): array
    {
        $locale = strtolower(trim($locale));
        $conn = DB::connection('pgsql_direct');

        $standby = $conn->table('search_index_state')
            ->where('index_family', $family)
            ->where('locale_code', $locale)
            ->where('status', 'standby')
            ->orderByDesc('generation')
            ->first();

        if ($standby === null) {
            throw new RuntimeException("No standby generation available for rollback on [{$family}:{$locale}].");
        }

        $alias = (string) $standby->alias_name;
        $targetCollection = (string) $standby->collection_name;
        $targetGen = (int) $standby->generation;

        $this->client->upsertAlias($alias, $targetCollection);

        $conn->transaction(function () use ($conn, $family, $locale, $standby): void {
            $conn->table('search_index_state')
                ->where('index_family', $family)
                ->where('locale_code', $locale)
                ->where('status', 'active')
                ->update(['status' => 'standby']);

            $conn->table('search_index_state')
                ->where('id', (int) $standby->id)
                ->update([
                    'status' => 'active',
                    'activated_at' => now(),
                ]);
        });

        $this->updateRedisGenerationPointer($family, $locale, $targetGen);

        return [
            'family' => $family,
            'locale' => $locale,
            'rolled_back_to_generation' => $targetGen,
            'collection' => $targetCollection,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectCanonicalDocuments(string $locale): array
    {
        $conn = DB::connection('pgsql_direct');
        $docs = [];

        foreach ($conn->table('hadiths')->where('state', 'published')->orderBy('id')->pluck('id') as $hid) {
            $doc = $this->docBuilder->buildHadithDocument((int) $hid, $locale);
            if ($doc !== null) {
                $docs[] = $doc;
            }
        }

        if ($locale === 'ar') {
            foreach ($conn->table('quran_verses')->orderBy('id')->pluck('id') as $vid) {
                $doc = $this->docBuilder->buildQuranVerseDocument((int) $vid, 'ar', null);
                if ($doc !== null) {
                    $docs[] = $doc;
                }
            }
        } else {
            $localeId = (int) ($conn->table('locales')->where('code', $locale)->value('id') ?? 0);
            if ($localeId > 0) {
                $editionIds = $conn->table('translation_editions')
                    ->where('locale_id', $localeId)
                    ->where('state', 'published')
                    ->pluck('id');
                foreach ($editionIds as $edId) {
                    foreach ($conn->table('quran_verses')->orderBy('id')->pluck('id') as $vid) {
                        $doc = $this->docBuilder->buildQuranVerseDocument((int) $vid, $locale, (int) $edId);
                        if ($doc !== null) {
                            $docs[] = $doc;
                        }
                    }
                }
            }
        }

        return $docs;
    }

    private function updateRedisGenerationPointer(string $family, string $locale, int $generation): void
    {
        try {
            Redis::connection('state')->command('setex', ["eh:search:gen:{$family}:{$locale}", 3600, (string) $generation]);
        } catch (Throwable) {
            // Ignore.
        }
    }
}
