<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\ReadModel\PublicReadService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicQuranController
{
    public function __construct(
        private readonly PublicReadService $reader,
    ) {}

    public function surah(Request $request, string $locale, string $slug, ?string $verse = null): Response
    {
        if ($verse !== null && (! ctype_digit($verse) || (int) $verse < 1)) {
            return response()->json(['error' => 'invalid_verse_number'], 422, ['Cache-Control' => 'private, no-store']);
        }

        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_surah', $verse);
    }

    public function meal(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_meal');
    }

    public function audio(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_audio_manifest');
    }

    public function transliteration(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_transliteration');
    }

    public function metadata(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_metadata');
    }

    public function relations(Request $request, string $locale, string $slug, ?string $scope = null): Response
    {
        if ($scope !== null && ! in_array($scope, ['sure', 'ayet', 'surah', 'verse'], true)) {
            return response()->json(['error' => 'invalid_scope'], 422, ['Cache-Control' => 'private, no-store']);
        }

        $suffix = $scope !== null ? "hadisler/kapsam/{$scope}" : 'hadisler';

        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'scripture_relation_surah', $suffix);
    }
}
