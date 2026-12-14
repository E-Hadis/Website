<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\ReadModel\PublicReadService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicHadithController
{
    public function __construct(
        private readonly PublicReadService $reader,
    ) {}

    public function show(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'hadith', $slug, 'hadith_detail');
    }

    public function isnad(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'hadith', $slug, 'isnad_graph', 'isnad');
    }

    public function relations(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'hadith', $slug, 'scripture_relation_hadith', 'baglantilar');
    }

    public function narration(Request $request, string $locale, string $id): Response
    {
        if (! ctype_digit($id) || (int) $id < 1) {
            return response()->json(['error' => 'invalid_narration_id'], 422, ['Cache-Control' => 'private, no-store']);
        }

        return $this->reader->serveByEntityId($request, $locale, 'hadith_narration', $id, 'narration_detail');
    }
}
