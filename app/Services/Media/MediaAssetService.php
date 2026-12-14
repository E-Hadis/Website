<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class MediaAssetService
{
    public function isPublishable(string $rightsState): bool
    {
        return in_array($rightsState, ['verified_mirror', 'link_only'], true);
    }

    /**
     * Register a media asset with SHA-256 storage key deduplication while preserving independent
     * per-source license_id and rights_state rows (§4.5.4). Never stores audio bytes in DB/Redis.
     *
     * @param  array{
     *     bytes?: ?string,
     *     sha256?: ?string,
     *     original_url?: ?string,
     *     mime_type: string,
     *     byte_size?: ?int,
     *     duration_ms?: ?int,
     *     bitrate?: ?int,
     *     license_id: int,
     *     source_version_id?: ?int,
     *     rights_state: string,
     *     extension?: string
     * }  $data
     */
    public function registerAsset(array $data): int
    {
        $conn = DB::connection('pgsql_direct');
        $bytes = $data['bytes'] ?? null;
        $sha256 = is_string($data['sha256'] ?? null) && strlen($data['sha256']) === 64
            ? strtolower($data['sha256'])
            : ($bytes !== null ? hash('sha256', $bytes) : '');

        $storageKey = null;
        if ($data['rights_state'] === 'verified_mirror') {
            // Reuse existing storage_key for identical SHA-256 bytes (dedupe).
            $existingKey = $conn->table('media_assets')
                ->where('sha256', $sha256)
                ->whereNotNull('storage_key')
                ->value('storage_key');

            if (is_string($existingKey) && $existingKey !== '') {
                $storageKey = $existingKey;
            } else {
                $ext = ltrim((string) ($data['extension'] ?? 'mp3'), '.');
                $storageKey = 'media/audio/'.substr($sha256, 0, 2).'/'.$sha256.'.'.$ext;
                if ($bytes !== null) {
                    Storage::disk('shared')->put($storageKey, $bytes);
                }
            }
        }

        return (int) $conn->table('media_assets')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sha256' => $sha256,
            'storage_key' => $storageKey,
            'original_url' => $data['original_url'] ?? null,
            'mime_type' => $data['mime_type'],
            'byte_size' => $data['byte_size'] ?? ($bytes !== null ? strlen($bytes) : null),
            'duration_ms' => $data['duration_ms'] ?? null,
            'bitrate' => $data['bitrate'] ?? null,
            'license_id' => $data['license_id'],
            'source_version_id' => $data['source_version_id'] ?? null,
            'rights_state' => $data['rights_state'],
            'review_state' => 'verified',
        ]);
    }
}
