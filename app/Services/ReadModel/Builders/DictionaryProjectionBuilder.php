<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class DictionaryProjectionBuilder implements ProjectionBuilderInterface
{
    public const ENTITY_ID_LOCALES = 1;

    public const ENTITY_ID_LICENSES = 2;

    public const ENTITY_ID_ROUTE_SEGMENTS = 3;

    public function supports(string $entityType, string $projectionKind): bool
    {
        if ($entityType === 'dict' && in_array($projectionKind, ['locales', 'licenses', 'route_segments'], true)) {
            return true;
        }

        return $entityType === 'data_source' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $targets = [];

        if ($table === 'locales') {
            $targets[] = new ProjectionTarget('dict', self::ENTITY_ID_LOCALES, 'global', 'locales');
        } elseif ($table === 'licenses') {
            $targets[] = new ProjectionTarget('dict', self::ENTITY_ID_LICENSES, 'global', 'licenses');
        } elseif ($table === 'localized_route_segments') {
            $targets[] = new ProjectionTarget('dict', self::ENTITY_ID_ROUTE_SEGMENTS, 'global', 'route_segments');
        } elseif ($table === 'data_sources') {
            foreach ($this->extractIds($event) as $id) {
                $targets[] = new ProjectionTarget('data_source', $id, 'global', 'detail');
            }
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        if ($target->entityType === 'dict' && $target->projectionKind === 'locales') {
            return $this->buildLocales();
        }

        if ($target->entityType === 'dict' && $target->projectionKind === 'licenses') {
            return $this->buildLicenses();
        }

        if ($target->entityType === 'dict' && $target->projectionKind === 'route_segments') {
            return $this->buildRouteSegments();
        }

        if ($target->entityType === 'data_source' && $target->projectionKind === 'detail') {
            return $this->buildDataSource($target->entityId);
        }

        return BuiltProjection::unpublishable('unsupported_target');
    }

    private function buildLocales(): BuiltProjection
    {
        $rows = DB::connection('pgsql_direct')
            ->table('locales')
            ->where('enabled', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'native_name', 'direction']);

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'native_name' => $row->native_name !== null ? (string) $row->native_name : null,
                'direction' => (string) $row->direction,
            ];
        }

        return BuiltProjection::publishable(['locales' => $items]);
    }

    private function buildLicenses(): BuiltProjection
    {
        $rows = DB::connection('pgsql_direct')
            ->table('licenses')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'url', 'attribution_required', 'attribution_text', 'commercial_allowed', 'derivatives_allowed']);

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'url' => $row->url !== null ? (string) $row->url : null,
                'attribution_required' => (bool) $row->attribution_required,
                'attribution_text' => $row->attribution_text !== null ? (string) $row->attribution_text : null,
                'commercial_allowed' => $row->commercial_allowed !== null ? (bool) $row->commercial_allowed : null,
                'derivatives_allowed' => $row->derivatives_allowed !== null ? (bool) $row->derivatives_allowed : null,
            ];
        }

        return BuiltProjection::publishable(['licenses' => $items]);
    }

    private function buildRouteSegments(): BuiltProjection
    {
        $rows = DB::connection('pgsql_direct')
            ->table('localized_route_segments as r')
            ->join('locales as l', 'l.id', '=', 'r.locale_id')
            ->orderBy('l.code')
            ->orderBy('r.entity_type')
            ->get(['l.code as locale_code', 'r.entity_type', 'r.segment']);

        $segments = [];
        foreach ($rows as $row) {
            $segments[(string) $row->locale_code][(string) $row->entity_type] = (string) $row->segment;
        }

        return BuiltProjection::publishable(['segments' => $segments]);
    }

    private function buildDataSource(int $id): BuiltProjection
    {
        $row = DB::connection('pgsql_direct')
            ->table('data_sources')
            ->where('id', $id)
            ->first(['id', 'key', 'name', 'provider', 'url', 'license_id', 'trust_status']);

        if ($row === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $row->trust_status !== 'approved') {
            return BuiltProjection::unpublishable('trust_status:'.(string) $row->trust_status);
        }

        $license = null;
        $dependencies = [];
        if ($row->license_id !== null) {
            $licenseId = (int) $row->license_id;
            $dependencies[] = ['source_type' => 'license', 'source_id' => $licenseId];
            $licRow = DB::connection('pgsql_direct')
                ->table('licenses')
                ->where('id', $licenseId)
                ->first(['id', 'code', 'name', 'url', 'attribution_required']);

            if ($licRow !== null) {
                $license = [
                    'id' => (int) $licRow->id,
                    'code' => (string) $licRow->code,
                    'name' => (string) $licRow->name,
                    'url' => $licRow->url !== null ? (string) $licRow->url : null,
                    'attribution_required' => (bool) $licRow->attribution_required,
                ];
            }
        }

        return BuiltProjection::publishable([
            'id' => (int) $row->id,
            'key' => (string) $row->key,
            'name' => (string) $row->name,
            'provider' => $row->provider !== null ? (string) $row->provider : null,
            'url' => $row->url !== null ? (string) $row->url : null,
            'license' => $license,
        ], $dependencies);
    }

    /**
     * @return list<int>
     */
    private function extractIds(OutboxEvent $event): array
    {
        $ids = [];
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        if (is_array($rawIds)) {
            foreach ($rawIds as $val) {
                if (is_numeric($val)) {
                    $ids[(int) $val] = (int) $val;
                }
            }
        }

        return array_values($ids);
    }
}
