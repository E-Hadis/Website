<?php

declare(strict_types=1);

namespace App\Services\Slug;

final readonly class SlugResolution
{
    public const STATUS_FOUND = 'found';

    public const STATUS_REDIRECT = 'redirect';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_NOT_FOUND = 'not_found';

    public function __construct(
        public string $status,
        public ?int $entityId = null,
        public ?string $publicId = null,
        public ?string $canonicalSlug = null,
        public ?string $redirectUrl = null,
        public int $revision = 0,
    ) {}

    public static function found(int $entityId, string $publicId, string $canonicalSlug, int $revision): self
    {
        return new self(
            status: self::STATUS_FOUND,
            entityId: $entityId,
            publicId: $publicId,
            canonicalSlug: $canonicalSlug,
            revision: $revision,
        );
    }

    public static function redirect(int $entityId, string $publicId, string $canonicalSlug, string $redirectUrl, int $revision): self
    {
        return new self(
            status: self::STATUS_REDIRECT,
            entityId: $entityId,
            publicId: $publicId,
            canonicalSlug: $canonicalSlug,
            redirectUrl: $redirectUrl,
            revision: $revision,
        );
    }

    public static function withdrawn(int $entityId, string $publicId, int $revision): self
    {
        return new self(
            status: self::STATUS_WITHDRAWN,
            entityId: $entityId,
            publicId: $publicId,
            revision: $revision,
        );
    }

    public static function notFound(): self
    {
        return new self(self::STATUS_NOT_FOUND);
    }
}
