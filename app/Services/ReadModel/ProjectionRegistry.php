<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use App\Models\OutboxEvent;

final class ProjectionRegistry
{
    /** @var array<int, ProjectionBuilderInterface> */
    private array $builders = [];

    /**
     * @param  iterable<ProjectionBuilderInterface>  $builders
     */
    public function __construct(iterable $builders = [])
    {
        foreach ($builders as $builder) {
            $this->register($builder);
        }
    }

    public function register(ProjectionBuilderInterface $builder): void
    {
        $this->builders[] = $builder;
    }

    public function builderFor(string $entityType, string $projectionKind): ?ProjectionBuilderInterface
    {
        foreach ($this->builders as $builder) {
            if ($builder->supports($entityType, $projectionKind)) {
                return $builder;
            }
        }

        return null;
    }

    /**
     * @return array<int, ProjectionTarget>
     */
    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $unique = [];
        foreach ($this->builders as $builder) {
            foreach ($builder->resolveTargetsFromOutbox($event) as $target) {
                $unique[$target->key()] = $target;
            }
        }

        return array_values($unique);
    }
}
