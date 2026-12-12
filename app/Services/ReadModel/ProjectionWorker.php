<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use App\Models\OutboxEvent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class ProjectionWorker
{
    public function __construct(
        private readonly ProjectionRegistry $registry,
        private readonly ReadModelStore $store,
        private readonly ProjectionMetrics $metrics,
    ) {}

    /**
     * Processes one batch of unprocessed or retryable outbox events using direct Postgres locks.
     */
    public function runOnce(?int $batchSize = null): int
    {
        $limit = $batchSize ?? max(1, (int) config('read_models.outbox.poll_batch_size', 50));

        /** @var array<int, array{event: OutboxEvent, targets: array<int, ProjectionTarget>, retry_only: bool}> $pendingSync */
        $pendingSync = DB::connection('pgsql_direct')->transaction(function () use ($limit): array {
            $rows = DB::connection('pgsql_direct')->select(<<<'SQL'
SELECT oe.id
FROM outbox_events oe
WHERE oe.processed_at IS NULL
   OR EXISTS (
       SELECT 1
       FROM outbox_sink_states oss
       WHERE oss.outbox_event_id = oe.id
         AND oss.sink_name IN ('snapshot', 'redis')
         AND oss.state = 'failed'
         AND (oss.next_retry_at IS NULL OR oss.next_retry_at <= now())
   )
ORDER BY oe.occurred_at ASC, oe.id ASC
LIMIT ?
FOR UPDATE OF oe SKIP LOCKED
SQL, [$limit]);

            if ($rows === []) {
                return [];
            }

            $ids = array_map(static fn (object $r): int => (int) $r->id, $rows);

            /** @var Collection<int, OutboxEvent> $events */
            $events = OutboxEvent::on('pgsql_direct')
                ->whereIn('id', $ids)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get();

            $work = [];

            foreach ($events as $event) {
                $snapshotState = DB::connection('pgsql_direct')
                    ->table('outbox_sink_states')
                    ->where('outbox_event_id', $event->id)
                    ->where('sink_name', 'snapshot')
                    ->value('state');

                $redisState = DB::connection('pgsql_direct')
                    ->table('outbox_sink_states')
                    ->where('outbox_event_id', $event->id)
                    ->where('sink_name', 'redis')
                    ->value('state');

                $retryOnly = ($snapshotState === 'acked' && $redisState === 'failed');

                $targets = $this->resolveAllTargets($event);

                if (! $retryOnly) {
                    foreach ($targets as $target) {
                        $this->upsertSnapshotForTarget($target, $event->aggregate_revision);
                    }

                    DB::connection('pgsql_direct')
                        ->table('outbox_sink_states')
                        ->where('outbox_event_id', $event->id)
                        ->where('sink_name', 'snapshot')
                        ->update([
                            'state' => 'acked',
                            'acked_revision' => $event->aggregate_revision,
                            'acked_at' => now(),
                            'last_error' => null,
                            'next_retry_at' => null,
                            'updated_at' => now(),
                        ]);
                }

                // Mark claim/snapshot handled so subsequent pollers do not re-build snapshots,
                // while clearing any currently due failed retry window until Redis outcome updates it.
                if ($redisState === 'failed') {
                    DB::connection('pgsql_direct')
                        ->table('outbox_sink_states')
                        ->where('outbox_event_id', $event->id)
                        ->where('sink_name', 'redis')
                        ->update([
                            'next_retry_at' => now()->addSeconds(30),
                            'updated_at' => now(),
                        ]);
                }

                DB::connection('pgsql_direct')
                    ->table('outbox_events')
                    ->where('id', $event->id)
                    ->update([
                        'processed_at' => now(),
                        'attempts' => $event->attempts + 1,
                    ]);

                $work[] = [
                    'event' => $event,
                    'targets' => $targets,
                    'retry_only' => $retryOnly,
                ];
            }

            return $work;
        });

        if ($pendingSync === []) {
            return 0;
        }

        foreach ($pendingSync as $item) {
            $event = $item['event'];
            $targets = $item['targets'];

            try {
                foreach ($targets as $target) {
                    $this->syncTargetToRedis($target);
                }

                DB::connection('pgsql_direct')
                    ->table('outbox_sink_states')
                    ->where('outbox_event_id', $event->id)
                    ->where('sink_name', 'redis')
                    ->update([
                        'state' => 'acked',
                        'acked_revision' => $event->aggregate_revision,
                        'acked_at' => now(),
                        'last_error' => null,
                        'next_retry_at' => null,
                        'updated_at' => now(),
                    ]);

                $lagMs = max(0.0, (microtime(true) - (float) $event->occurred_at->getTimestamp()) * 1000.0);
                $this->metrics->recordLagMs($lagMs);
                $this->metrics->increment('events_processed');
            } catch (Throwable $e) {
                $this->markRedisSinkFailed($event->id, $e);
                $this->metrics->increment('redis_failures');
            }
        }

        return count($pendingSync);
    }

    /**
     * Rebuilds and publishes a single projection target idempotently (used by worker & CLI).
     */
    public function buildAndPublishTarget(ProjectionTarget $target, int $minRevision = 1, bool $syncRedis = true): bool
    {
        $changed = DB::connection('pgsql_direct')->transaction(
            fn (): bool => $this->upsertSnapshotForTarget($target, $minRevision)
        );

        if ($syncRedis) {
            $this->syncTargetToRedis($target);
        }

        return $changed;
    }

    public function syncTargetToRedis(ProjectionTarget $target): bool
    {
        $head = DB::connection('pgsql_direct')
            ->table('read_model_heads as h')
            ->join('read_model_snapshots as s', 's.id', '=', 'h.snapshot_id')
            ->where('h.entity_type', $target->entityType)
            ->where('h.entity_id', $target->entityId)
            ->where('h.locale', $target->locale)
            ->where('h.projection_kind', $target->projectionKind)
            ->first([
                'h.published_revision',
                'h.status',
                's.body_or_uri',
                's.etag',
                's.content_digest',
                's.is_withdrawn',
            ]);

        if ($head === null) {
            return false;
        }

        $revision = (int) $head->published_revision;
        $status = (string) $head->status;
        $payloadKey = CacheKey::payload(
            $target->entityType,
            $target->entityId,
            $target->locale,
            $target->projectionKind,
            $revision,
        );

        if ($status !== 'published' || (bool) $head->is_withdrawn) {
            $switched = $this->store->repairCacheHead(
                entityType: $target->entityType,
                entityId: $target->entityId,
                locale: $target->locale,
                projectionKind: $target->projectionKind,
                revision: $revision,
                status: $status === 'tombstone' ? 'tombstone' : 'withdrawn',
                payloadKey: $payloadKey,
            );

            if ($switched) {
                $this->metrics->increment('redis_head_switches');
            }

            return true;
        }

        $body = $this->resolveSnapshotBody((string) $head->body_or_uri);

        // Write body payload FIRST, verify without exceptions, and ONLY THEN switch the head pointer.
        $this->store->putPayload(
            payloadKey: $payloadKey,
            body: $body,
            etag: (string) $head->etag,
            contentDigest: (string) $head->content_digest,
            revision: $revision,
        );

        $switched = $this->store->repairCacheHead(
            entityType: $target->entityType,
            entityId: $target->entityId,
            locale: $target->locale,
            projectionKind: $target->projectionKind,
            revision: $revision,
            status: 'published',
            payloadKey: $payloadKey,
        );

        if ($target->entityType === 'slug') {
            $decoded = json_decode($body, true);
            if (is_array($decoded) && isset($decoded['normalized_slug'], $decoded['locale'], $decoded['entity_type'])) {
                $directKey = CacheKey::slug(
                    (string) $decoded['locale'],
                    (string) $decoded['entity_type'],
                    (string) $decoded['normalized_slug'],
                );
                $directNeg = CacheKey::slugNegative(
                    (string) $decoded['locale'],
                    (string) $decoded['entity_type'],
                    (string) $decoded['normalized_slug'],
                );
                $this->store->putDirectMonotonic(
                    key: $directKey,
                    negativeKey: $directNeg,
                    body: $body,
                    etag: (string) $head->etag,
                    contentDigest: (string) $head->content_digest,
                    revision: $revision,
                );
            }
        }

        if ($switched) {
            $this->metrics->increment('redis_head_switches');
        }

        return true;
    }

    /**
     * @return array<int, ProjectionTarget>
     */
    private function resolveAllTargets(OutboxEvent $event): array
    {
        $targets = [];
        foreach ($this->registry->resolveTargetsFromOutbox($event) as $target) {
            $targets[$target->key()] = $target;
        }

        $sourceIds = [];
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        if (is_array($rawIds)) {
            foreach ($rawIds as $id) {
                if (is_numeric($id)) {
                    $sourceIds[(int) $id] = (int) $id;
                }
            }
        }

        $sourceTypes = array_values(array_unique([
            $event->aggregate_type,
            (string) ($event->payload['table'] ?? $event->aggregate_type),
        ]));

        if ($sourceIds !== []) {
            $dependents = DB::connection('pgsql_direct')
                ->table('projection_dependencies')
                ->whereIn('source_type', $sourceTypes)
                ->whereIn('source_id', array_values($sourceIds))
                ->get(['dependent_entity_type', 'dependent_entity_id', 'dependent_locale', 'dependent_kind']);

            foreach ($dependents as $dep) {
                $depTarget = new ProjectionTarget(
                    entityType: (string) $dep->dependent_entity_type,
                    entityId: (int) $dep->dependent_entity_id,
                    locale: (string) $dep->dependent_locale,
                    projectionKind: (string) $dep->dependent_kind,
                );
                $targets[$depTarget->key()] = $depTarget;
            }
        }

        return array_values($targets);
    }

    private function upsertSnapshotForTarget(ProjectionTarget $target, int $minRevision): bool
    {
        $builder = $this->registry->builderFor($target->entityType, $target->projectionKind);
        if ($builder === null) {
            return false;
        }

        $built = $builder->build($target);

        $current = DB::connection('pgsql_direct')
            ->table('read_model_heads as h')
            ->join('read_model_snapshots as s', 's.id', '=', 'h.snapshot_id')
            ->where('h.entity_type', $target->entityType)
            ->where('h.entity_id', $target->entityId)
            ->where('h.locale', $target->locale)
            ->where('h.projection_kind', $target->projectionKind)
            ->first(['h.published_revision', 'h.status', 's.content_digest']);

        $currentRevision = $current !== null ? (int) $current->published_revision : 0;
        $targetRevision = max($currentRevision + 1, $minRevision);

        $jobIdempotencyKey = $target->idempotencyKey($targetRevision);
        DB::connection('pgsql_direct')->statement(<<<'SQL'
INSERT INTO projection_jobs (idempotency_key, entity_type, entity_id, locale, projection_kind, target_revision, state, available_at, created_at, updated_at)
VALUES (?, ?, ?, ?, ?, ?, 'running', now(), now(), now())
ON CONFLICT (idempotency_key) DO UPDATE SET state = 'running', updated_at = now()
SQL, [
            $jobIdempotencyKey,
            $target->entityType,
            $target->entityId,
            $target->locale,
            $target->projectionKind,
            $targetRevision,
        ]);

        if (! $built->publishable) {
            if ($current === null || (string) $current->status !== 'published') {
                // Never publish draft/restricted/unverified records to snapshots or Redis.
                $this->completeJob($jobIdempotencyKey);

                return false;
            }

            $withdrawnDigest = SnapshotRecord::makeDigest('withdrawn:'.$targetRevision);
            $withdrawnEtag = '"withdrawn-'.$targetRevision.'"';

            $snapshotId = $this->insertImmutableSnapshot(
                target: $target,
                revision: $targetRevision,
                bodyOrUri: '',
                etag: $withdrawnEtag,
                contentDigest: $withdrawnDigest,
                byteLength: 0,
                isWithdrawn: true,
            );

            $this->upsertHeadMonotonic($target, $targetRevision, $snapshotId, 'withdrawn');
            $this->completeJob($jobIdempotencyKey);
            $this->metrics->increment('snapshots_written');

            return true;
        }

        if ($current !== null && (string) $current->status === 'published' && (string) $current->content_digest === $built->contentDigest) {
            // Unchanged digest: skip redundant snapshot revision write (§6.4.1).
            $this->syncDependencies($target, $built->dependencies);
            $this->completeJob($jobIdempotencyKey);
            $this->metrics->increment('snapshots_deduped');

            return false;
        }

        $byteLength = strlen($built->body);
        $inlineMax = max(1024, (int) config('read_models.snapshot_inline_max_bytes', 65536));
        $bodyOrUri = $built->body;

        if ($byteLength > $inlineMax) {
            $relPath = sprintf(
                'snapshots/%s/%d/%s/%s/rev-%d.json',
                $target->entityType,
                $target->entityId,
                $target->locale,
                $target->projectionKind,
                $targetRevision
            );
            Storage::disk('shared')->put($relPath, $built->body);
            $bodyOrUri = 'disk://'.$relPath;
        }

        $snapshotId = $this->insertImmutableSnapshot(
            target: $target,
            revision: $targetRevision,
            bodyOrUri: $bodyOrUri,
            etag: $built->etag,
            contentDigest: $built->contentDigest,
            byteLength: $byteLength,
            isWithdrawn: false,
        );

        $this->upsertHeadMonotonic($target, $targetRevision, $snapshotId, 'published');
        $this->syncDependencies($target, $built->dependencies);
        $this->completeJob($jobIdempotencyKey);
        $this->metrics->increment('snapshots_written');

        return true;
    }

    private function insertImmutableSnapshot(
        ProjectionTarget $target,
        int $revision,
        string $bodyOrUri,
        string $etag,
        string $contentDigest,
        int $byteLength,
        bool $isWithdrawn,
    ): int {
        DB::connection('pgsql_direct')->statement(<<<'SQL'
INSERT INTO read_model_snapshots (
    entity_type, entity_id, locale, projection_kind, revision, format_version,
    body_or_uri, etag, content_digest, byte_length, is_withdrawn, created_at
)
VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, now())
ON CONFLICT (entity_type, entity_id, locale, projection_kind, revision, format_version) DO NOTHING
SQL, [
            $target->entityType,
            $target->entityId,
            $target->locale,
            $target->projectionKind,
            $revision,
            $bodyOrUri,
            $etag,
            $contentDigest,
            $byteLength,
            $isWithdrawn,
        ]);

        return (int) DB::connection('pgsql_direct')
            ->table('read_model_snapshots')
            ->where('entity_type', $target->entityType)
            ->where('entity_id', $target->entityId)
            ->where('locale', $target->locale)
            ->where('projection_kind', $target->projectionKind)
            ->where('revision', $revision)
            ->where('format_version', 1)
            ->value('id');
    }

    private function upsertHeadMonotonic(ProjectionTarget $target, int $revision, int $snapshotId, string $status): void
    {
        DB::connection('pgsql_direct')->statement(<<<'SQL'
INSERT INTO read_model_heads (
    entity_type, entity_id, locale, projection_kind, published_revision, snapshot_id, status, published_at, updated_at
)
VALUES (?, ?, ?, ?, ?, ?, ?, now(), now())
ON CONFLICT (entity_type, entity_id, locale, projection_kind) DO UPDATE SET
    published_revision = EXCLUDED.published_revision,
    snapshot_id = EXCLUDED.snapshot_id,
    status = EXCLUDED.status,
    published_at = EXCLUDED.published_at,
    updated_at = now()
WHERE read_model_heads.published_revision < EXCLUDED.published_revision
   OR (read_model_heads.published_revision = EXCLUDED.published_revision
       AND EXCLUDED.status IN ('withdrawn', 'tombstone')
       AND read_model_heads.status = 'published')
SQL, [
            $target->entityType,
            $target->entityId,
            $target->locale,
            $target->projectionKind,
            $revision,
            $snapshotId,
            $status,
        ]);
    }

    /**
     * @param  array<int, array{source_type: string, source_id: int}>  $dependencies
     */
    private function syncDependencies(ProjectionTarget $target, array $dependencies): void
    {
        DB::connection('pgsql_direct')
            ->table('projection_dependencies')
            ->where('dependent_entity_type', $target->entityType)
            ->where('dependent_entity_id', $target->entityId)
            ->where('dependent_locale', $target->locale)
            ->where('dependent_kind', $target->projectionKind)
            ->delete();

        if ($dependencies === []) {
            return;
        }

        $rows = [];
        foreach ($dependencies as $dep) {
            $dedupeKey = $dep['source_type'].':'.$dep['source_id'];
            $rows[$dedupeKey] = [
                'source_type' => $dep['source_type'],
                'source_id' => $dep['source_id'],
                'dependent_entity_type' => $target->entityType,
                'dependent_entity_id' => $target->entityId,
                'dependent_locale' => $target->locale,
                'dependent_kind' => $target->projectionKind,
            ];
        }

        DB::connection('pgsql_direct')
            ->table('projection_dependencies')
            ->insertOrIgnore(array_values($rows));
    }

    private function completeJob(string $idempotencyKey): void
    {
        DB::connection('pgsql_direct')
            ->table('projection_jobs')
            ->where('idempotency_key', $idempotencyKey)
            ->update([
                'state' => 'completed',
                'updated_at' => now(),
            ]);
    }

    private function markRedisSinkFailed(int $eventId, Throwable $error): void
    {
        $row = DB::connection('pgsql_direct')
            ->table('outbox_sink_states')
            ->where('outbox_event_id', $eventId)
            ->where('sink_name', 'redis')
            ->first(['attempts']);

        $attempts = ((int) ($row->attempts ?? 0)) + 1;
        $maxAttempts = max(1, (int) config('read_models.outbox.max_attempts', 5));

        if ($attempts >= $maxAttempts) {
            DB::connection('pgsql_direct')
                ->table('outbox_sink_states')
                ->where('outbox_event_id', $eventId)
                ->where('sink_name', 'redis')
                ->update([
                    'state' => 'dead_letter',
                    'attempts' => $attempts,
                    'last_error' => mb_substr($error->getMessage(), 0, 2000),
                    'next_retry_at' => null,
                    'updated_at' => now(),
                ]);

            $this->metrics->increment('dead_letters');

            return;
        }

        $backoffSchedule = config('read_models.outbox.retry_backoff_seconds', [2, 10, 30, 120, 300]);
        $index = min($attempts - 1, max(0, count($backoffSchedule) - 1));
        $baseSeconds = (int) ($backoffSchedule[$index] ?? 10);
        $jitter = random_int(0, max(1, (int) floor($baseSeconds * 0.25)));

        DB::connection('pgsql_direct')
            ->table('outbox_sink_states')
            ->where('outbox_event_id', $eventId)
            ->where('sink_name', 'redis')
            ->update([
                'state' => 'failed',
                'attempts' => $attempts,
                'last_error' => mb_substr($error->getMessage(), 0, 2000),
                'next_retry_at' => now()->addSeconds($baseSeconds + $jitter),
                'updated_at' => now(),
            ]);
    }

    private function resolveSnapshotBody(string $bodyOrUri): string
    {
        if (! str_starts_with($bodyOrUri, 'disk://')) {
            return $bodyOrUri;
        }

        $path = substr($bodyOrUri, strlen('disk://'));
        $contents = Storage::disk('shared')->get($path);

        return is_string($contents) ? $contents : '';
    }
}
