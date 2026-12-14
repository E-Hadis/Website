<?php

declare(strict_types=1);

namespace App\Services\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TypesenseClient
{
    private string $baseUrl;

    private string $searchKey;

    private string $writeKey;

    private int $timeoutSeconds;

    public function __construct()
    {
        $protocol = (string) config('search.typesense.protocol', 'http');
        $host = (string) config('search.typesense.host', 'typesense');
        $port = (int) config('search.typesense.port', 8108);

        $this->baseUrl = "{$protocol}://{$host}:{$port}";
        $this->writeKey = (string) config('search.typesense.write_key', '');
        $this->searchKey = (string) config('search.typesense.search_key', '') ?: $this->writeKey;
        $this->timeoutSeconds = max(1, (int) config('search.typesense.timeout_seconds', 2));
    }

    public function searchHttp(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeaders([
                'X-TYPESENSE-API-KEY' => $this->searchKey,
                'Connection' => 'keep-alive',
            ])
            ->timeout($this->timeoutSeconds);
    }

    public function writeHttp(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withHeaders([
                'X-TYPESENSE-API-KEY' => $this->writeKey,
                'Connection' => 'keep-alive',
            ])
            ->timeout(max(5, $this->timeoutSeconds * 3));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function createCollection(array $schema): array
    {
        $resp = $this->writeHttp()->post('/collections', $schema);
        if (! $resp->successful() && $resp->status() !== 409) {
            throw new RuntimeException('Typesense createCollection failed: HTTP '.$resp->status().' '.$resp->body());
        }

        /** @var array<string, mixed> $json */
        $json = $resp->json() ?? [];

        return $json;
    }

    public function deleteCollection(string $collectionName): bool
    {
        $resp = $this->writeHttp()->delete('/collections/'.rawurlencode($collectionName));

        return $resp->successful() || $resp->status() === 404;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCollection(string $collectionName): ?array
    {
        $resp = $this->writeHttp()->get('/collections/'.rawurlencode($collectionName));
        if ($resp->status() === 404) {
            return null;
        }
        if (! $resp->successful()) {
            throw new RuntimeException('Typesense getCollection failed: HTTP '.$resp->status());
        }

        /** @var array<string, mixed> $json */
        $json = $resp->json() ?? [];

        return $json;
    }

    /**
     * Atomically point alias to target collection (zero-downtime switch/rollback — §7.2).
     *
     * @return array<string, mixed>
     */
    public function upsertAlias(string $aliasName, string $collectionName): array
    {
        $resp = $this->writeHttp()->put('/aliases/'.rawurlencode($aliasName), [
            'collection_name' => $collectionName,
        ]);
        if (! $resp->successful()) {
            throw new RuntimeException('Typesense upsertAlias failed: HTTP '.$resp->status().' '.$resp->body());
        }

        /** @var array<string, mixed> $json */
        $json = $resp->json() ?? [];

        return $json;
    }

    /**
     * Bulk JSONL import endpoint (returns raw Response for mandatory per-line validation — §6.4).
     */
    public function importJsonl(string $collectionName, string $jsonlPayload, string $action = 'upsert'): Response
    {
        return $this->writeHttp()
            ->withBody($jsonlPayload, 'text/plain')
            ->post('/collections/'.rawurlencode($collectionName).'/documents/import?action='.rawurlencode($action));
    }

    public function deleteDocument(string $collectionName, string $docId): bool
    {
        $resp = $this->writeHttp()->delete('/collections/'.rawurlencode($collectionName).'/documents/'.rawurlencode($docId));

        return $resp->successful() || $resp->status() === 404;
    }

    /**
     * Single-round-trip Typesense multi_search for main hits + disjunctive facets (§7.2).
     *
     * @param  list<array<string, mixed>>  $searches
     * @param  array<string, mixed>  $commonParams
     * @return array<string, mixed>
     */
    public function multiSearch(array $searches, array $commonParams = []): array
    {
        $query = $commonParams !== [] ? '?'.http_build_query($commonParams) : '';
        $resp = $this->searchHttp()->post('/multi_search'.$query, [
            'searches' => $searches,
        ]);

        if (! $resp->successful()) {
            throw new RuntimeException('Typesense multi_search failed: HTTP '.$resp->status().' '.$resp->body());
        }

        /** @var array<string, mixed> $json */
        $json = $resp->json() ?? [];

        return $json;
    }
}
