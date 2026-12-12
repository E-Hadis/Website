<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use App\Services\ReadModel\SnapshotRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Tests\Integration\IntegrationTestCase;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;

final class ResponseDeliveryTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(RedisCircuitBreaker::class)->reset();
        Redis::connection('state')->command('del', [[CacheKey::head('work', 901, 'global', 'detail')]]);
        Redis::connection('cache')->command('del', [[
            CacheKey::headCache('work', 901, 'global', 'detail'),
            CacheKey::negative('work', 901, 'global', 'detail'),
            CacheKey::work(901, 'global', 1),
        ]]);
    }

    public function test_cached_bytes_serves_200_and_304_with_zero_sql_and_etag_only_on_304(): void
    {
        $store = app(ReadModelStore::class);
        $body = '{"id":901,"title":"Sahih Muslim","preSerialized":true}';
        $etag = SnapshotRecord::makeEtag($body);
        $digest = SnapshotRecord::makeDigest($body);
        $key = CacheKey::work(901, 'global', 1);

        $store->putPayload($key, $body, $etag, $digest, 1);
        $this->assertTrue($store->switchHeadMonotonic('work', 901, 'global', 'detail', 1, 'published', $key));

        // Warm Lua SHA1 caches once before measuring warm HTTP round-trips.
        $store->atomicReadEtag('work', 901, 'global', 'detail');
        $store->atomicReadFull('work', 901, 'global', 'detail');

        $warmQuery = QueryCounter::measure(function () use ($body, $etag): void {
            $redis200 = RedisMonitor::measure(fn () => $this->get('/_test/delivery/cached/901'));
            $resp200 = $redis200->result();
            $resp200->assertStatus(200);
            $resp200->assertHeader('ETag', $etag);
            $resp200->assertHeader('X-Delivery-Mode', 'cached_bytes');
            $resp200->assertHeader('Vary', 'Accept-Encoding');
            $this->assertStringContainsString('public', (string) $resp200->headers->get('Cache-Control'));
            $this->assertSame($body, $resp200->getContent());
            $this->assertSame((string) strlen($body), (string) $resp200->headers->get('Content-Length'));

            // 304 checks ETag without pulling payload body (uses atomicReadEtag, 1 round-trip).
            $redis304 = RedisMonitor::measure(fn () => $this->withHeaders([
                'If-None-Match' => '"other", W/'.$etag,
            ])->get('/_test/delivery/cached/901'));
            $resp304 = $redis304->result();
            $resp304->assertStatus(304);
            $resp304->assertHeader('ETag', $etag);
            $resp304->assertHeader('X-Delivery-Mode', 'no_body');
            $this->assertSame('', $resp304->getContent());
            $redis304->assertMaxRedisRoundTrips(1, 'cache');
        });

        $warmQuery->assertZeroSql();
    }

    public function test_streaming_modes_and_terminal_records_and_no_body_and_sse_private_headers(): void
    {
        // Stream HTML
        $htmlResp = $this->get('/_test/delivery/stream-html?delay_ms=0');
        $htmlResp->assertStatus(200);
        $htmlResp->assertHeader('X-Accel-Buffering', 'no');
        $htmlResp->assertHeader('X-Delivery-Mode', 'stream_html');
        $htmlContent = $htmlResp->streamedContent();
        $this->assertStringContainsString('chunk-1', $htmlContent);
        $this->assertStringContainsString('chunk-3', $htmlContent);

        // HEAD on stream_html returns no_body without streaming
        $headResp = $this->head('/_test/delivery/stream-html?delay_ms=0');
        $headResp->assertStatus(200);
        $headResp->assertHeader('X-Delivery-Mode', 'no_body');
        $this->assertSame('', $headResp->getContent());

        // Stream JSON
        $jsonResp = $this->get('/_test/delivery/stream-json');
        $jsonResp->assertStatus(200);
        $jsonResp->assertHeader('X-Delivery-Mode', 'stream_json');
        $decodedJson = json_decode($jsonResp->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $decodedJson['count']);
        $this->assertSame('alpha', $decodedJson['items'][0]['label']);

        // NDJSON completion
        $ndjsonOk = $this->get('/_test/delivery/ndjson?delay_ms=0&count=3');
        $ndjsonOk->assertStatus(200);
        $ndjsonOk->assertHeader('X-Delivery-Mode', 'ndjson');
        $lines = array_values(array_filter(explode("\n", trim($ndjsonOk->streamedContent()))));
        $this->assertCount(4, $lines);
        $this->assertStringContainsString('"status":"completed"', $lines[3]);

        // NDJSON runtime failure never emits completed
        $ndjsonErr = $this->get('/_test/delivery/ndjson?delay_ms=0&count=3&fail_at=2');
        $ndjsonErr->assertStatus(200);
        $errBody = $ndjsonErr->streamedContent();
        $this->assertStringContainsString('"status":"error"', $errBody);
        $this->assertStringNotContainsString('"status":"completed"', $errBody);

        // SSE enforces private, no-store and forwards Last-Event-ID
        $sseResp = $this->withHeaders(['Last-Event-ID' => '41'])->get('/_test/delivery/sse');
        $sseResp->assertStatus(200);
        $sseResp->assertHeader('X-Delivery-Mode', 'sse');
        $sseCache = (string) $sseResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $sseCache);
        $this->assertStringContainsString('no-store', $sseCache);
        $sseContent = $sseResp->streamedContent();
        $this->assertStringContainsString('"after":"41"', $sseContent);

        // MediaRange redirect (no PHP byte proxying)
        $mediaResp = $this->get('/_test/delivery/media-range');
        $mediaResp->assertStatus(302);
        $mediaResp->assertHeader('Location', 'https://cdn.e-hadis.net/audio/sample-001.mp3');
        $mediaResp->assertHeader('Accept-Ranges', 'bytes');

        // NoBody 204
        $noBodyResp = $this->get('/_test/delivery/no-body');
        $noBodyResp->assertStatus(204);
        $noBodyResp->assertHeader('X-Delivery-Mode', 'no_body');
        $this->assertSame('', $noBodyResp->getContent());
    }

    public function test_zero_rtt_early_data_rejects_mutations_with_425_and_5xx_never_caches_publicly(): void
    {
        $rejected = $this->post('/_test/delivery/zero-rtt', [], ['Early-Data' => '1']);
        $rejected->assertStatus(425);
        $rejected->assertHeader('X-Zero-Rtt-Rejected', '1');
        $rejectedCache = (string) $rejected->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $rejectedCache);

        $accepted = $this->post('/_test/delivery/zero-rtt');
        $accepted->assertStatus(202);

        // Safe GET remains permitted even with Early-Data: 1
        $safeGet = $this->get('/_test/delivery/no-body', ['Early-Data' => '1']);
        $safeGet->assertStatus(204);

        // 5xx via ResponseDelivery always forces private, no-store regardless of requested policy.
        /** @var ResponseDelivery $delivery */
        $delivery = app(ResponseDelivery::class);
        $errResp = $delivery->noBody(503, CacheHeaderPolicy::publicDefault());
        $errCache = (string) $errResp->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $errCache);
        $this->assertStringContainsString('no-store', $errCache);
        $this->assertStringNotContainsString('public', $errCache);

        // Request helper sanity check.
        $req = Request::create('/_test/delivery/no-body', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => '"abc"']);
        $this->assertTrue($delivery->matchesIfNoneMatch($req, '"abc"'));
        $this->assertFalse($delivery->matchesIfNoneMatch($req, '"xyz"'));
    }
}
