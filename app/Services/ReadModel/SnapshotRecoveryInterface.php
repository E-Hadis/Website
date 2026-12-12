<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

interface SnapshotRecoveryInterface
{
    public function findLatest(string $entityType, int $entityId, string $locale, string $projectionKind): ?SnapshotRecord;
}
