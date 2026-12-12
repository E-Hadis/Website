<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use App\Models\OutboxEvent;

interface ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool;

    /**
     * @return array<int, ProjectionTarget>
     */
    public function resolveTargetsFromOutbox(OutboxEvent $event): array;

    public function build(ProjectionTarget $target): BuiltProjection;
}
