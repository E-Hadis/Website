<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\DataSource;
use App\Models\License;
use App\Models\SourceVersion;
use Illuminate\Support\Facades\DB;

class SourceRegistryService
{
    /**
     * Idempotently register or return the pinned (source_id, sha256) source_versions record.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{data_source: DataSource, source_version: SourceVersion, created: bool}
     */
    public function register(
        string $sourceKey,
        string $externalVersion,
        string $sha256,
        string $rawUri,
        array $manifest,
    ): array {
        return DB::transaction(function () use ($sourceKey, $externalVersion, $sha256, $rawUri, $manifest): array {
            $licenseCode = (string) config('imports.hadith_kg.license_code', 'CC-BY-4.0');

            /** @var License $license */
            $license = License::query()->firstOrCreate(
                ['code' => $licenseCode],
                [
                    'name' => (string) config('imports.hadith_kg.license_name', 'Creative Commons Attribution 4.0 International'),
                    'url' => (string) config('imports.hadith_kg.license_url', 'https://creativecommons.org/licenses/by/4.0/'),
                    'attribution_template' => 'Data derived from emadjumaah/hadith-kg (CC BY 4.0)',
                    'allows_redistribution' => true,
                    'allows_modification' => true,
                    'requires_attribution' => true,
                ],
            );

            /** @var DataSource $source */
            $source = DataSource::query()->firstOrCreate(
                ['key' => $sourceKey],
                [
                    'name' => (string) config('imports.hadith_kg.source_name', $sourceKey),
                    'provider' => (string) config('imports.hadith_kg.provider', 'unknown'),
                    'url' => (string) config('imports.hadith_kg.url', ''),
                    'license_id' => $license->id,
                    'trust_status' => 'pending_review',
                ],
            );

            $normalizedHash = strtolower(trim($sha256));

            /** @var SourceVersion|null $existing */
            $existing = SourceVersion::query()
                ->where('source_id', $source->id)
                ->where('sha256', $normalizedHash)
                ->first();

            if ($existing instanceof SourceVersion) {
                if ($existing->manifest_json === null) {
                    $existing->manifest_json = $manifest;
                    $existing->save();
                }

                return [
                    'data_source' => $source,
                    'source_version' => $existing,
                    'created' => false,
                ];
            }

            /** @var SourceVersion $version */
            $version = SourceVersion::query()->create([
                'source_id' => $source->id,
                'external_version' => $externalVersion,
                'sha256' => $normalizedHash,
                'retrieved_at' => now(),
                'raw_uri' => $rawUri,
                'manifest_json' => $manifest,
            ]);

            return [
                'data_source' => $source,
                'source_version' => $version,
                'created' => true,
            ];
        });
    }
}
