<?php

declare(strict_types=1);

namespace App\Services\Import\Contracts;

use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use SQLite3;

interface ImportStepMapper
{
    public function stepCode(): string;

    public function sourceTable(): string;

    /**
     * Step codes that must have run before this step (§8 deterministic order).
     *
     * @return list<string>
     */
    public function dependencies(): array;

    /**
     * Keyset-paginated read from read-only SQLite source.
     *
     * @return list<array{source_key: string, payload: array<string, mixed>}>
     */
    public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array;

    /**
     * Merge a staged chunk into canonical PostgreSQL tables inside the chunk transaction.
     *
     * @param  list<array{source_key: string, payload: array<string, mixed>, payload_sha256: string, raw_record_id: int, raw_changed: bool}>  $rows
     */
    public function processChunk(StepContext $context, array $rows): StepResult;
}
