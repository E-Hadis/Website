<?php

declare(strict_types=1);

namespace App\Services\Quran;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class RecitationIntegrityValidator
{
    public function validateRecitationTextCompatibility(int $riwayaId, int $textVersionId): void
    {
        $conn = DB::connection('pgsql_direct');
        $riwaya = $conn->table('quran_riwayat')->where('id', $riwayaId)->first(['code', 'text_version_riwaya_code']);
        $tv = $conn->table('quran_text_versions')->where('id', $textVersionId)->first(['riwaya']);

        if ($riwaya === null || $tv === null) {
            throw new InvalidArgumentException('Invalid riwaya_id or text_version_id.');
        }

        if (strtolower((string) $riwaya->text_version_riwaya_code) !== strtolower((string) $tv->riwaya)) {
            throw new InvalidArgumentException(
                "Riwaya [{$riwaya->code}] ({$riwaya->text_version_riwaya_code}) is incompatible with text_version riwaya [{$tv->riwaya}]."
            );
        }
    }

    public function validateAudioTiming(int $surahAudioId, int $verseTextId, int $startMs, int $endMs): void
    {
        if ($startMs < 0 || $startMs >= $endMs) {
            throw new InvalidArgumentException("Invalid timing range [{$startMs}..{$endMs}].");
        }

        $conn = DB::connection('pgsql_direct');
        $sa = $conn->table('quran_surah_audio as qsa')
            ->join('quran_recitations as qr', 'qr.id', '=', 'qsa.recitation_id')
            ->join('media_assets as ma', 'ma.id', '=', 'qsa.media_asset_id')
            ->where('qsa.id', $surahAudioId)
            ->first(['qsa.surah_id', 'qr.text_version_id', 'ma.duration_ms']);

        if ($sa === null) {
            throw new InvalidArgumentException("quran_surah_audio #{$surahAudioId} not found.");
        }

        if ($sa->duration_ms !== null && $endMs > (int) $sa->duration_ms) {
            throw new InvalidArgumentException("Timing end_ms ({$endMs}) exceeds media duration_ms ({$sa->duration_ms}).");
        }

        $vt = $conn->table('quran_verse_texts as qvt')
            ->join('quran_verses as qv', 'qv.id', '=', 'qvt.verse_id')
            ->where('qvt.id', $verseTextId)
            ->first(['qv.surah_id', 'qvt.version_id']);

        if ($vt === null) {
            throw new InvalidArgumentException("quran_verse_texts #{$verseTextId} not found.");
        }

        if ((int) $vt->surah_id !== (int) $sa->surah_id || (int) $vt->version_id !== (int) $sa->text_version_id) {
            throw new InvalidArgumentException(
                "verse_text_id #{$verseTextId} (surah={$vt->surah_id}, tv={$vt->version_id}) does not match surah_audio #{$surahAudioId} (surah={$sa->surah_id}, tv={$sa->text_version_id})."
            );
        }
    }
}
