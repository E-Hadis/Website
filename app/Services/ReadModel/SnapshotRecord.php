<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

final readonly class SnapshotRecord
{
    public function __construct(
        public string $entityType,
        public int $entityId,
        public string $locale,
        public string $projectionKind,
        public int $revision,
        public string $status,
        public string $body,
        public string $etag,
        public string $contentDigest,
        public bool $isWithdrawn = false,
        public ?string $payloadKey = null,
    ) {}

    public static function makeEtag(string $body): string
    {
        return '"'.hash('sha256', $body).'"';
    }

    public static function makeDigest(string $body): string
    {
        return hash('sha256', $body);
    }
}
