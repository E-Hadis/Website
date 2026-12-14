<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\Reader\ReadingSelectionService;
use App\Services\ReadModel\ReadModelPayload;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class PublicReaderController
{
    public function __construct(
        private readonly ReadingSelectionService $reader,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function verseSelection(Request $request, string $locale, int $surah, int $verse, string $refs): Response
    {
        try {
            $parsed = $this->reader->parseTypedRefs($refs);
            $result = $this->reader->readVerseSelection($surah, $verse, $parsed);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => 'invalid_reader_selection',
                'message' => $e->getMessage(),
            ], 422, [
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, follow',
            ]);
        }

        $body = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = ReadModelPayload::hit(
            body: $body,
            etag: $result['etag'],
            contentDigest: hash('sha256', $body),
            revision: 1,
        );

        return $this->delivery->cachedBytes(
            request: $request,
            payload: $payload,
            policy: CacheHeaderPolicy::publicDefault(60, 300),
            contentType: 'application/json; charset=utf-8',
            headers: [
                'Vary' => 'Accept-Encoding, X-Inertia',
                'X-Robots-Tag' => 'noindex, follow',
            ],
        );
    }
}
