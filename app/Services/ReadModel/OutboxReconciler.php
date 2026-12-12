<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Support\Facades\DB;

final class OutboxReconciler
{
    public function __construct(
        private readonly ProjectionWorker $worker,
        private readonly ReadModelStore $store,
    ) {}

    /**
     * Repairs Redis heads/payloads drifted from read_model_heads and resets failed/dead-lettered sinks.
     *
     * @return array{checked_heads: int, repaired_redis: int, retried_sinks: int}
     */
    public function reconcile(bool $includeDeadLetter = false, int $chunkSize = 200): array
    {
        $checked = 0;
        $repaired = 0;
        $retriedSinks = 0;

        DB::connection('pgsql_direct')
            ->table('read_model_heads')
            ->orderBy('id')
            ->chunk($chunkSize, function ($heads) use (&$checked, &$repaired): void {
                foreach ($heads as $head) {
                    $checked++;

                    $target = new ProjectionTarget(
                        entityType: (string) $head->entity_type,
                        entityId: (int) $head->entity_id,
                        locale: (string) $head->locale,
                        projectionKind: (string) $head->projection_kind,
                    );

                    $durable = $this->store->readDurableHead(
                        $target->entityType,
                        $target->entityId,
                        $target->locale,
                        $target->projectionKind,
                    );

                    $cached = $this->store->atomicReadFull(
                        $target->entityType,
                        $target->entityId,
                        $target->locale,
                        $target->projectionKind,
                    );

                    $expectedRev = (int) $head->published_revision;
                    $expectedStatus = (string) $head->status;

                    $needsRepair = $durable === null
                        || $durable['revision'] < $expectedRev
                        || $durable['status'] !== $expectedStatus
                        || ($expectedStatus === 'published' && (! $cached->isHit() || $cached->revision < $expectedRev))
                        || ($expectedStatus !== 'published' && ! $cached->isWithdrawn());

                    if ($needsRepair) {
                        $this->worker->syncTargetToRedis($target);
                        $repaired++;
                    }
                }
            });

        $statesToReset = $includeDeadLetter ? ['failed', 'dead_letter'] : ['failed'];
        $retriedSinks = DB::connection('pgsql_direct')
            ->table('outbox_sink_states')
            ->where('sink_name', 'redis')
            ->whereIn('state', $statesToReset)
            ->update([
                'state' => 'failed',
                'next_retry_at' => now(),
                'updated_at' => now(),
            ]);

        while ($this->worker->runOnce() > 0) {
            // Drain newly re-armed outbox retry events cleanly.
        }

        return [
            'checked_heads' => $checked,
            'repaired_redis' => $repaired,
            'retried_sinks' => $retriedSinks,
        ];
    }

    /**
     * Maintenance-only bulk warm strictly from durable read_model_heads + read_model_snapshots (zero canonical JOINs).
     */
    public function warmFromSnapshots(int $chunkSize = 200): int
    {
        $warmed = 0;

        DB::connection('pgsql_direct')
            ->table('read_model_heads as h')
            ->join('read_model_snapshots as s', 's.id', '=', 'h.snapshot_id')
            ->orderBy('h.id')
            ->select([
                'h.id',
                'h.entity_type',
                'h.entity_id',
                'h.locale',
                'h.projection_kind',
                'h.published_revision',
                'h.status',
                's.body_or_uri',
                's.etag',
                's.content_digest',
            ])
            ->chunkById($chunkSize, function ($rows) use (&$warmed): void {
                foreach ($rows as $row) {
                    $revision = (int) $row->published_revision;
                    $status = (string) $row->status;
                    $payloadKey = CacheKey::payload(
                        (string) $row->entity_type,
                        (int) $row->entity_id,
                        (string) $row->locale,
                        (string) $row->projection_kind,
                        $revision,
                    );

                    if ($status === 'published') {
                        $body = (string) $row->body_or_uri;
                        if (str_starts_with($body, 'disk://')) {
                            $target = new ProjectionTarget(
                                (string) $row->entity_type,
                                (int) $row->entity_id,
                                (string) $row->locale,
                                (string) $row->projection_kind,
                            );
                            $this->worker->syncTargetToRedis($target);
                        } else {
                            $this->store->putPayload(
                                payloadKey: $payloadKey,
                                body: $body,
                                etag: (string) $row->etag,
                                contentDigest: (string) $row->content_digest,
                                revision: $revision,
                            );
                            $this->store->repairCacheHead(
                                entityType: (string) $row->entity_type,
                                entityId: (int) $row->entity_id,
                                locale: (string) $row->locale,
                                projectionKind: (string) $row->projection_kind,
                                revision: $revision,
                                status: 'published',
                                payloadKey: $payloadKey,
                            );
                        }
                    } else {
                        $this->store->repairCacheHead(
                            entityType: (string) $row->entity_type,
                            entityId: (int) $row->entity_id,
                            locale: (string) $row->locale,
                            projectionKind: (string) $row->projection_kind,
                            revision: $revision,
                            status: $status,
                            payloadKey: $payloadKey,
                        );
                    }

                    $warmed++;
                }
            }, 'h.id', 'id');

        return $warmed;
    }
}
