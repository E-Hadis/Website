<?php

declare(strict_types=1);

namespace App\Services\Http;

final readonly class CacheHeaderPolicy
{
    public function __construct(
        public string $cacheControl,
        public string $vary = 'Accept-Encoding',
        public bool $isPublic = false,
    ) {}

    public static function publicDefault(int $maxAge = 60, int $sMaxAge = 300): self
    {
        return new self(
            cacheControl: sprintf('public, max-age=%d, s-maxage=%d', $maxAge, $sMaxAge),
            vary: 'Accept-Encoding',
            isPublic: true,
        );
    }

    public static function publicSwr(int $maxAge = 60, int $sMaxAge = 300, int $swr = 60): self
    {
        return new self(
            cacheControl: sprintf('public, max-age=%d, s-maxage=%d, stale-while-revalidate=%d', $maxAge, $sMaxAge, $swr),
            vary: 'Accept-Encoding',
            isPublic: true,
        );
    }

    public static function immutable(int $maxAge = 31536000): self
    {
        return new self(
            cacheControl: sprintf('public, max-age=%d, immutable', $maxAge),
            vary: 'Accept-Encoding',
            isPublic: true,
        );
    }

    public static function privateNoStore(): self
    {
        return new self(
            cacheControl: 'private, no-store',
            vary: 'Accept-Encoding',
            isPublic: false,
        );
    }

    /**
     * @return array<string, string>
     */
    public function toHeaders(): array
    {
        return [
            'Cache-Control' => $this->cacheControl,
            'Vary' => $this->vary,
        ];
    }
}
