<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class DatabaseSnapshotRecovery implements SnapshotRecoveryInterface
{
    public function findLatest(string $entityType, int $entityId, string $locale, string $projectionKind): ?SnapshotRecord
    {
        $row = DB::connection('pgsql')
            ->table('read_model_heads as h')
            ->join('read_model_snapshots as s', 's.id', '=', 'h.snapshot_id')
            ->where('h.entity_type', $entityType)
            ->where('h.entity_id', $entityId)
            ->where('h.locale', $locale)
            ->where('h.projection_kind', $projectionKind)
            ->select([
                'h.published_revision',
                'h.status',
                's.body_or_uri',
                's.etag',
                's.content_digest',
                's.is_withdrawn',
            ])
            ->first();

        if ($row === null) {
            return null;
        }

        $rawBodyOrUri = (string) $row->body_or_uri;
        $body = $this->resolveBody($rawBodyOrUri);

        return new SnapshotRecord(
            entityType: $entityType,
            entityId: $entityId,
            locale: $locale,
            projectionKind: $projectionKind,
            revision: (int) $row->published_revision,
            status: (string) $row->status,
            body: $body,
            etag: (string) $row->etag,
            contentDigest: (string) $row->content_digest,
            isWithdrawn: (bool) $row->is_withdrawn || $row->status !== 'published',
        );
    }

    private function resolveBody(string $bodyOrUri): string
    {
        if (! str_starts_with($bodyOrUri, 'disk://')) {
            return $bodyOrUri;
        }

        $relativePath = substr($bodyOrUri, strlen('disk://'));
        $contents = Storage::disk('shared')->get($relativePath);
        if (! is_string($contents)) {
            throw new RuntimeException("Snapshot body file missing at [{$bodyOrUri}].");
        }

        return $contents;
    }
}
