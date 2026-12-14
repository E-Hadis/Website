<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Contribution\ComparisonService;
use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\ReadModel\ReadModelPayload;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class ComparisonController
{
    public function __construct(
        private readonly ComparisonService $comparison,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function compareVerse(Request $request, string $locale, int $surah, int $verse, string $editions): Response
    {
        $rawIds = array_filter(explode(',', $editions), static fn (string $v): bool => ctype_digit(trim($v)));
        $editionIds = array_map(static fn (string $v): int => (int) trim($v), $rawIds);

        try {
            $result = $this->comparison->compareVerseEditions($surah, $verse, $editionIds);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => 'invalid_comparison',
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
