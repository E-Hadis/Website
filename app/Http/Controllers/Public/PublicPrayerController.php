<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\Prayer\PrayerTimeService;
use App\Services\ReadModel\ReadModelPayload;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class PublicPrayerController
{
    public function __construct(
        private readonly PrayerTimeService $prayerTimes,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function monthly(Request $request, string $locale, string $country, string $city, string $method, string $yearMonth): Response
    {
        try {
            $data = $this->prayerTimes->getMonthlyCalendar($country, $city, $method, $yearMonth, $locale);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid_prayer_request', 'message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        }

        if ($data === null) {
            return $this->delivery->noBody(404, CacheHeaderPolicy::privateNoStore());
        }

        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = ReadModelPayload::hit(
            body: $body,
            etag: $data['etag'],
            contentDigest: hash('sha256', $body),
            revision: 1,
        );

        return $this->delivery->cachedBytes(
            request: $request,
            payload: $payload,
            policy: CacheHeaderPolicy::publicDefault(300, 3600),
            contentType: 'application/json; charset=utf-8',
        );
    }
}
