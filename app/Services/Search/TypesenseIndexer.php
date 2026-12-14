<?php

declare(strict_types=1);

namespace App\Services\Search;

use RuntimeException;

final class TypesenseIndexer
{
    public function __construct(
        private readonly TypesenseClient $client,
    ) {}

    /**
     * Bulk JSONL upsert with MANDATORY per-line validation (§6.4, §7.2).
     * Typesense returns HTTP 200 even when individual JSONL lines fail; we parse every line and
     * report exact failed lines so outbox_sink_states is NEVER falsely acknowledged.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return array{total: int, succeeded: int, failed: int, errors: list<array{line: int, id: ?string, error: string}>}
     */
    public function importDocuments(string $collectionName, array $documents): array
    {
        if ($documents === []) {
            return ['total' => 0, 'succeeded' => 0, 'failed' => 0, 'errors' => []];
        }

        $lines = [];
        foreach ($documents as $doc) {
            $lines[] = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $jsonl = implode("\n", $lines);

        $resp = $this->client->importJsonl($collectionName, $jsonl, 'upsert');
        if (! $resp->successful()) {
            throw new RuntimeException('Typesense JSONL import HTTP failure: '.$resp->status().' '.$resp->body());
        }

        $rawLines = preg_split('/\r?\n/', trim($resp->body())) ?: [];
        $succeeded = 0;
        $failed = 0;
        $errors = [];

        foreach ($rawLines as $idx => $rawLine) {
            if ($rawLine === '') {
                continue;
            }
            $parsed = json_decode($rawLine, true);
            if (! is_array($parsed) || ! ($parsed['success'] ?? false)) {
                $failed++;
                $docId = isset($documents[$idx]['id']) ? (string) $documents[$idx]['id'] : null;
                $errors[] = [
                    'line' => $idx + 1,
                    'id' => $docId,
                    'error' => is_array($parsed) ? (string) ($parsed['error'] ?? 'unknown_error') : 'malformed_jsonl_response',
                ];
            } else {
                $succeeded++;
            }
        }

        if ($succeeded + $failed !== count($documents)) {
            $missing = count($documents) - ($succeeded + $failed);
            $failed += max(0, $missing);
            $errors[] = ['line' => 0, 'id' => null, 'error' => 'response_line_count_mismatch'];
        }

        return [
            'total' => count($documents),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    public function deleteDocument(string $collectionName, string $docId): bool
    {
        return $this->client->deleteDocument($collectionName, $docId);
    }
}
