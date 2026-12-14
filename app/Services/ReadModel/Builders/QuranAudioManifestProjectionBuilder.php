<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\Media\MediaAssetService;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class QuranAudioManifestProjectionBuilder implements ProjectionBuilderInterface
{
    public function __construct(
        private readonly MediaAssetService $mediaService = new MediaAssetService,
    ) {}

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'quran_audio' && $projectionKind === 'manifest';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $surahAudioIds = [];
        $conn = DB::connection('pgsql_direct');

        if (in_array($table, ['quran_surah_audio', 'quran_audio_timings'], true)) {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $surahAudioIds[(int) $val] = (int) $val;
                    }
                }
            }
        } elseif ($table === 'media_assets') {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            $assetIds = [];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $assetIds[] = (int) $val;
                    }
                }
            }
            if ($assetIds !== []) {
                foreach ($conn->table('quran_surah_audio')->whereIn('media_asset_id', $assetIds)->pluck('id') as $id) {
                    if (is_numeric($id)) {
                        $surahAudioIds[(int) $id] = (int) $id;
                    }
                }
            }
        }

        $targets = [];
        foreach ($surahAudioIds as $id) {
            $targets[] = new ProjectionTarget('quran_audio', $id, 'global', 'manifest');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $sa = $conn->table('quran_surah_audio as qsa')
            ->join('quran_recitations as qr', 'qr.id', '=', 'qsa.recitation_id')
            ->join('media_assets as ma', 'ma.id', '=', 'qsa.media_asset_id')
            ->where('qsa.id', $target->entityId)
            ->first([
                'qsa.id',
                'qsa.recitation_id',
                'qsa.surah_id',
                'qsa.revision',
                'qsa.state',
                'qr.reciter_id',
                'qr.riwaya_id',
                'qr.style_code',
                'ma.id as media_asset_id',
                'ma.sha256',
                'ma.storage_key',
                'ma.original_url',
                'ma.mime_type',
                'ma.byte_size',
                'ma.duration_ms',
                'ma.rights_state',
            ]);

        if ($sa === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $sa->state !== 'active') {
            return BuiltProjection::unpublishable('state:'.(string) $sa->state);
        }

        if (! $this->mediaService->isPublishable((string) $sa->rights_state)) {
            return BuiltProjection::unpublishable('rights_state:'.(string) $sa->rights_state);
        }

        $timings = $conn->table('quran_audio_timings')
            ->where('surah_audio_id', $target->entityId)
            ->orderBy('ordinal')
            ->get(['verse_text_id', 'ordinal', 'start_ms', 'end_ms']);

        // Manifest carries ONLY metadata + URL/storage_key + timings (0 audio bytes in Redis/DB — §4.5.4).
        return BuiltProjection::publishable([
            'id' => (int) $sa->id,
            'recitation_id' => (int) $sa->recitation_id,
            'reciter_id' => (int) $sa->reciter_id,
            'surah_id' => (int) $sa->surah_id,
            'style_code' => (string) $sa->style_code,
            'revision' => (int) $sa->revision,
            'media' => [
                'sha256' => (string) $sa->sha256,
                'storage_key' => $sa->storage_key !== null ? (string) $sa->storage_key : null,
                'original_url' => $sa->original_url !== null ? (string) $sa->original_url : null,
                'mime_type' => (string) $sa->mime_type,
                'byte_size' => $sa->byte_size !== null ? (int) $sa->byte_size : null,
                'duration_ms' => $sa->duration_ms !== null ? (int) $sa->duration_ms : null,
                'rights_state' => (string) $sa->rights_state,
            ],
            'timings' => $timings->map(static fn (object $t): array => [
                'verse_text_id' => (int) $t->verse_text_id,
                'ordinal' => (int) $t->ordinal,
                'start_ms' => (int) $t->start_ms,
                'end_ms' => (int) $t->end_ms,
            ])->all(),
        ], [
            ['source_type' => 'media_asset', 'source_id' => (int) $sa->media_asset_id],
            ['source_type' => 'person', 'source_id' => (int) $sa->reciter_id],
        ]);
    }
}
