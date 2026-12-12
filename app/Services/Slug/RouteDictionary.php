<?php

declare(strict_types=1);

namespace App\Services\Slug;

use App\Services\ReadModel\ReadModelStore;
use Database\Seeders\LocalizedRouteSegmentSeeder;

final class RouteDictionary
{
    public const ENTITY_ID_ROUTE_SEGMENTS = 3;

    public function __construct(
        private readonly ReadModelStore $store,
    ) {}

    public function segmentFor(string $localeCode, string $entityType): string
    {
        $locale = strtolower(trim($localeCode));
        $map = $this->allSegmentsByLocale();

        if (isset($map[$locale][$entityType])) {
            return $map[$locale][$entityType];
        }

        if (isset(LocalizedRouteSegmentSeeder::DEFAULT_SEGMENTS[$locale][$entityType])) {
            return LocalizedRouteSegmentSeeder::DEFAULT_SEGMENTS[$locale][$entityType];
        }

        return LocalizedRouteSegmentSeeder::DEFAULT_SEGMENTS['en'][$entityType] ?? $entityType;
    }

    /**
     * @return list<string>
     */
    public function allSegmentsFlat(): array
    {
        $all = [];
        foreach ($this->allSegmentsByLocale() as $localeMap) {
            foreach ($localeMap as $seg) {
                $all[] = $seg;
            }
        }

        return array_values(array_unique($all));
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function allSegmentsByLocale(): array
    {
        $payload = $this->store->atomicReadFull('dict', self::ENTITY_ID_ROUTE_SEGMENTS, 'global', 'route_segments');
        if (! $payload->isHit() || $payload->body === '') {
            return LocalizedRouteSegmentSeeder::DEFAULT_SEGMENTS;
        }

        $decoded = json_decode($payload->body, true);
        if (! is_array($decoded) || ! isset($decoded['segments']) || ! is_array($decoded['segments'])) {
            return LocalizedRouteSegmentSeeder::DEFAULT_SEGMENTS;
        }

        /** @var array<string, array<string, string>> $segments */
        $segments = $decoded['segments'];

        return $segments;
    }
}
