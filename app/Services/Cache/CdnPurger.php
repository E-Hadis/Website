<?php

declare(strict_types=1);

namespace App\Services\Cache;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CdnPurger
{
    /** @var list<array{urls: list<string>, tags: list<string>, mode: string, ok: bool, error: ?string}> */
    private array $history = [];

    /**
     * Purge URLs (or Cache-Tags when supported by the Cloudflare plan).
     * Never throws on transient CDN failures so Redis tombstones are never blocked (§6.4.1 / TASK-0403).
     *
     * @param  list<string>  $urls
     * @param  list<string>  $tags
     * @return array{ok: bool, mode: string, count: int, error: ?string}
     */
    public function purge(array $urls, array $tags = []): array
    {
        $driver = (string) config('cdn.driver', 'log');
        $supportsTags = (bool) config('cdn.cloudflare.supports_cache_tags', false);
        $mode = ($supportsTags && $tags !== []) ? 'tags' : 'urls';

        $cleanUrls = array_values(array_unique(array_filter($urls, static fn (string $u): bool => $u !== '')));
        $cleanTags = array_values(array_unique(array_filter($tags, static fn (string $t): bool => $t !== '')));

        if ($driver !== 'cloudflare') {
            $entry = ['urls' => $cleanUrls, 'tags' => $cleanTags, 'mode' => $mode, 'ok' => true, 'error' => null];
            $this->history[] = $entry;
            Log::info('cdn.purge.recorded', $entry);

            return ['ok' => true, 'mode' => $mode, 'count' => $mode === 'tags' ? count($cleanTags) : count($cleanUrls), 'error' => null];
        }

        $zoneId = (string) config('cdn.cloudflare.zone_id', '');
        $token = (string) config('cdn.cloudflare.api_token', '');
        if ($zoneId === '' || $token === '') {
            $err = 'Cloudflare zone_id or api_token missing.';
            $this->history[] = ['urls' => $cleanUrls, 'tags' => $cleanTags, 'mode' => $mode, 'ok' => false, 'error' => $err];

            return ['ok' => false, 'mode' => $mode, 'count' => 0, 'error' => $err];
        }

        try {
            $payload = $mode === 'tags' ? ['tags' => $cleanTags] : ['files' => $cleanUrls];
            $resp = Http::withToken($token)
                ->timeout((int) config('cdn.cloudflare.timeout_seconds', 5))
                ->post("https://api.cloudflare.com/client/v4/zones/{$zoneId}/purge_cache", $payload);

            $ok = $resp->successful();
            $err = $ok ? null : 'HTTP '.$resp->status();
            $this->history[] = ['urls' => $cleanUrls, 'tags' => $cleanTags, 'mode' => $mode, 'ok' => $ok, 'error' => $err];

            return ['ok' => $ok, 'mode' => $mode, 'count' => $mode === 'tags' ? count($cleanTags) : count($cleanUrls), 'error' => $err];
        } catch (Throwable $e) {
            $this->history[] = ['urls' => $cleanUrls, 'tags' => $cleanTags, 'mode' => $mode, 'ok' => false, 'error' => $e->getMessage()];

            return ['ok' => false, 'mode' => $mode, 'count' => 0, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return list<array{urls: list<string>, tags: list<string>, mode: string, ok: bool, error: ?string}>
     */
    public function history(): array
    {
        return $this->history;
    }
}
