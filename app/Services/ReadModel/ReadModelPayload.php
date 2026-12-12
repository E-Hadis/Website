<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

final readonly class ReadModelPayload
{
    public const STATUS_HIT = 'HIT';

    public const STATUS_NEGATIVE_HIT = 'NEGATIVE_HIT';

    public const STATUS_TOMBSTONE = 'TOMBSTONE';

    public const STATUS_MISS = 'MISS';

    public function __construct(
        public string $status,
        public string $body = '',
        public string $etag = '',
        public string $contentDigest = '',
        public int $revision = 0,
        public bool $isNegative = false,
        public bool $isWithdrawn = false,
    ) {}

    public static function miss(): self
    {
        return new self(self::STATUS_MISS);
    }

    public static function negativeHit(int $revision = 0): self
    {
        return new self(
            status: self::STATUS_NEGATIVE_HIT,
            revision: $revision,
            isNegative: true,
        );
    }

    public static function tombstone(int $revision): self
    {
        return new self(
            status: self::STATUS_TOMBSTONE,
            revision: $revision,
            isWithdrawn: true,
        );
    }

    public static function hit(string $body, string $etag, string $contentDigest, int $revision): self
    {
        return new self(
            status: self::STATUS_HIT,
            body: $body,
            etag: $etag,
            contentDigest: $contentDigest,
            revision: $revision,
        );
    }

    public function isHit(): bool
    {
        return $this->status === self::STATUS_HIT;
    }

    public function isNegativeHit(): bool
    {
        return $this->status === self::STATUS_NEGATIVE_HIT;
    }

    public function isWithdrawn(): bool
    {
        return $this->status === self::STATUS_TOMBSTONE || $this->isWithdrawn;
    }

    public function isMiss(): bool
    {
        return $this->status === self::STATUS_MISS;
    }
}
