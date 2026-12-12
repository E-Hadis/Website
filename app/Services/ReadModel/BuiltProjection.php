<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

final readonly class BuiltProjection
{
    /**
     * @param  array<int, array{source_type: string, source_id: int}>  $dependencies
     */
    public function __construct(
        public bool $publishable,
        public string $body = '',
        public string $etag = '',
        public string $contentDigest = '',
        public array $dependencies = [],
        public ?string $reason = null,
    ) {}

    /**
     * @param  array<array-key, mixed>|string  $payload
     * @param  array<int, array{source_type: string, source_id: int}>  $dependencies
     */
    public static function publishable(array|string $payload, array $dependencies = []): self
    {
        $body = is_string($payload)
            ? $payload
            : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $digest = SnapshotRecord::makeDigest($body);

        return new self(
            publishable: true,
            body: $body,
            etag: SnapshotRecord::makeEtag($body),
            contentDigest: $digest,
            dependencies: $dependencies,
        );
    }

    public static function unpublishable(string $reason = 'non_publishable'): self
    {
        return new self(
            publishable: false,
            reason: $reason,
        );
    }
}
