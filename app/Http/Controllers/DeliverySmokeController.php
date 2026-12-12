<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\ReadModel\ReadModelStore;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class DeliverySmokeController extends Controller
{
    public function cachedBytes(Request $request, ResponseDelivery $delivery, ReadModelStore $store, int $id): Response
    {
        $meta = $store->getMetaForEtag('work', $id, 'global', 'detail');
        if ($meta->isHit() && $delivery->matchesIfNoneMatch($request, $meta->etag)) {
            return $delivery->noBody(304, CacheHeaderPolicy::publicDefault(), [
                'ETag' => $meta->etag,
            ]);
        }

        $payload = $store->getPreSerialized('work', $id, 'global', 'detail');

        return $delivery->cachedBytes($request, $payload, CacheHeaderPolicy::publicDefault());
    }

    public function streamHtml(Request $request, ResponseDelivery $delivery): Response
    {
        $delayUs = max(0, min(500_000, (int) $request->query('delay_ms', 40) * 1000));

        return $delivery->streamHtml($request, function () use ($delayUs): iterable {
            yield "<!doctype html><html><body><div id=\"head\">chunk-1</div>\n";
            if ($delayUs > 0) {
                usleep($delayUs);
            }
            yield "<div id=\"mid\">chunk-2</div>\n";
            if ($delayUs > 0) {
                usleep($delayUs);
            }
            yield "<div id=\"tail\">chunk-3</div></body></html>\n";
        }, CacheHeaderPolicy::publicDefault(), 'smoke-html-v1');
    }

    public function streamJson(Request $request, ResponseDelivery $delivery): Response
    {
        return $delivery->streamJson($request, static function (): iterable {
            yield 'items' => (static function (): iterable {
                yield ['id' => 1, 'label' => 'alpha'];
                yield ['id' => 2, 'label' => 'beta'];
            })();
            yield 'count' => 2;
        }, CacheHeaderPolicy::publicDefault(), 'smoke-json-v1');
    }

    public function ndjson(Request $request, ResponseDelivery $delivery): Response
    {
        $delayUs = max(0, min(500_000, (int) $request->query('delay_ms', 50) * 1000));
        $count = max(1, min(2000, (int) $request->query('count', 3)));
        $failAt = $request->query('fail_at') !== null ? (int) $request->query('fail_at') : null;

        return $delivery->ndjson($request, static function () use ($delayUs, $count, $failAt): iterable {
            for ($i = 1; $i <= $count; $i++) {
                if ($failAt !== null && $i === $failAt) {
                    throw new RuntimeException('Simulated stream failure');
                }
                yield ['seq' => $i, 'payload' => str_repeat('x', 16)];
                if ($delayUs > 0) {
                    usleep($delayUs);
                }
            }
        }, CacheHeaderPolicy::publicDefault(), 'smoke-ndjson-v1');
    }

    public function sse(Request $request, ResponseDelivery $delivery): Response
    {
        return $delivery->sse($request, static function (?string $lastId): iterable {
            yield ['id' => '1', 'event' => 'progress', 'data' => ['step' => 1, 'after' => $lastId]];
            yield ['id' => '2', 'event' => 'done', 'data' => ['step' => 2]];
        }, 5);
    }

    public function mediaRange(ResponseDelivery $delivery): Response
    {
        return $delivery->mediaRange('https://cdn.e-hadis.net/audio/sample-001.mp3');
    }

    public function noBody(ResponseDelivery $delivery): Response
    {
        return $delivery->noBody(204, CacheHeaderPolicy::privateNoStore());
    }

    public function zeroRttProbe(ResponseDelivery $delivery): Response
    {
        return $delivery->noBody(202, CacheHeaderPolicy::privateNoStore(), ['X-Mutation-Accepted' => '1']);
    }
}
