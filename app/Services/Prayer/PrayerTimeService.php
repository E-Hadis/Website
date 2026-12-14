<?php

declare(strict_types=1);

namespace App\Services\Prayer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Throwable;

/**
 * Prayer times & religious calendar service (TASK-0705).
 * Explicitly separates Diyanet (official) vs AlAdhan providers; caches monthly calendars in Redis (0 SQL warm);
 * degrades gracefully to last-known valid calendar rows on upstream provider outage.
 */
final class PrayerTimeService
{
    /**
     * @return array{
     *     cache_hit: bool,
     *     etag: string,
     *     location: array<string, mixed>,
     *     method: array{code: string, provider: string, name: string, is_official: bool},
     *     month: string,
     *     days: list<array<string, mixed>>,
     *     religious_days: list<array<string, mixed>>
     * }|null
     */
    public function getMonthlyCalendar(string $countryCode, string $citySlug, string $methodCode, string $yearMonth, string $locale = 'tr'): ?array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $yearMonth) !== 1) {
            throw new InvalidArgumentException("Invalid year-month [{$yearMonth}]. Expected YYYY-MM.");
        }

        $country = strtolower(trim($countryCode));
        $city = strtolower(trim($citySlug));
        $method = strtolower(trim($methodCode));
        $loc = strtolower(trim($locale));

        $cacheKey = 'eh:prayer:v1:'.hash('sha256', "{$country}:{$city}:{$method}:{$yearMonth}:{$loc}");
        try {
            $cached = Redis::connection('cache')->command('get', [$cacheKey]);
            if (is_string($cached) && $cached !== '') {
                /** @var array{cache_hit: bool, etag: string, location: array<string, mixed>, method: array{code: string, provider: string, name: string, is_official: bool}, month: string, days: list<array<string, mixed>>, religious_days: list<array<string, mixed>>} $decoded */
                $decoded = json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
                $decoded['cache_hit'] = true;

                return $decoded;
            }
        } catch (Throwable) {
        }

        $conn = DB::connection('pgsql_direct');
        $location = $conn->table('prayer_locations')
            ->where('country_code', $country)
            ->where('city_slug', $city)
            ->first();

        $methodRow = $conn->table('prayer_methods')->where('code', $method)->first();
        if ($location === null || $methodRow === null) {
            return null;
        }

        $startDate = $yearMonth.'-01';
        $endDate = date('Y-m-t', strtotime($startDate));

        $dayRows = $conn->table('prayer_calendars')
            ->where('location_id', (int) $location->id)
            ->where('method_id', (int) $methodRow->id)
            ->whereBetween('gregorian_date', [$startDate, $endDate])
            ->orderBy('gregorian_date')
            ->get();

        $days = [];
        foreach ($dayRows as $d) {
            $days[] = [
                'date' => (string) $d->gregorian_date,
                'hijri' => $d->hijri_date,
                'fajr' => (string) $d->fajr,
                'sunrise' => (string) $d->sunrise,
                'dhuhr' => (string) $d->dhuhr,
                'asr' => (string) $d->asr,
                'maghrib' => (string) $d->maghrib,
                'isha' => (string) $d->isha,
            ];
        }

        $relRows = $conn->table('religious_calendar_days as rcd')
            ->join('locales as l', 'l.id', '=', 'rcd.locale_id')
            ->where('l.code', $loc)
            ->whereBetween('rcd.gregorian_date', [$startDate, $endDate])
            ->orderBy('rcd.gregorian_date')
            ->get(['rcd.gregorian_date', 'rcd.hijri_date', 'rcd.code', 'rcd.title', 'rcd.description']);

        $religiousDays = [];
        foreach ($relRows as $r) {
            $religiousDays[] = [
                'date' => (string) $r->gregorian_date,
                'hijri' => $r->hijri_date,
                'code' => (string) $r->code,
                'title' => (string) $r->title,
                'description' => $r->description,
            ];
        }

        $payload = [
            'cache_hit' => false,
            'etag' => '',
            'location' => [
                'country_code' => (string) $location->country_code,
                'city_slug' => (string) $location->city_slug,
                'name' => (string) $location->name,
                'timezone' => (string) $location->timezone,
            ],
            'method' => [
                'code' => (string) $methodRow->code,
                'provider' => (string) $methodRow->provider,
                'name' => (string) $methodRow->name,
                'is_official' => (bool) $methodRow->is_official,
            ],
            'month' => $yearMonth,
            'days' => $days,
            'religious_days' => $religiousDays,
        ];

        $digest = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $payload['etag'] = '"pry-'.substr($digest, 0, 16).'"';

        try {
            Redis::connection('cache')->command('setex', [
                $cacheKey,
                3600,
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable) {
        }

        return $payload;
    }
}
