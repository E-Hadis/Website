<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

final readonly class ProjectionTarget
{
    public function __construct(
        public string $entityType,
        public int $entityId,
        public string $locale = 'global',
        public string $projectionKind = 'detail',
    ) {}

    public function key(): string
    {
        return "{$this->entityType}:{$this->entityId}:{$this->locale}:{$this->projectionKind}";
    }

    public function idempotencyKey(int $revision): string
    {
        return hash('sha256', "{$this->entityType}|{$this->entityId}|{$this->locale}|{$this->projectionKind}|{$revision}");
    }
}
