<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Documentation\DocsManifestBuilder;
use App\Services\Documentation\DocumentationService;
use App\Services\Documentation\MarkdownRenderer;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ReadModelStore;
use App\Services\Search\SearchQuery;
use App\Services\Search\SearchService;
use App\Services\Search\TypesenseClient;
use App\Services\Security\RouteRateLimiter;
use App\Services\Seo\SeoMetaResolver;
use App\Services\Seo\SitemapBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Throwable;

final class Phase5PublicBackendTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_public_read_routes_zero_sql_etag_304_no_cookie_and_error_codes(): void
    {
        /** @var ReadModelStore $store */
        $store = app(ReadModelStore::class);

        // Pre-warm a person detail projection in Redis (no DB needed on warm read!)
        $body = json_encode(['id' => 42, 'name' => 'Imam Bukhari'], JSON_THROW_ON_ERROR);
        $etag = '"person-42-v1"';
        $payloadKey = CacheKey::payload('person', 42, 'tr', 'person_detail', 1);
        $store->putPayload($payloadKey, $body, $etag, hash('sha256', $body), 1);
        $store->switchHeadMonotonic('person', 42, 'tr', 'person_detail', 1, 'published', $payloadKey);

        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });

        // 1. Warm stable-ID read -> 200, 0 SQL, no Set-Cookie, valid ETag
        $res = $this->get('/tr/raviler/id/42');
        $res->assertStatus(200);
        $this->assertSame(0, $sqlCount);
        $this->assertEmpty($res->headers->getCookies());
        $res->assertHeader('ETag', $etag);
        $this->assertStringContainsString('Imam Bukhari', (string) $res->getContent());

        // 2. Conditional GET with If-None-Match -> 304 No Body, 0 SQL
        $sqlCount = 0;
        $res304 = $this->withHeader('If-None-Match', $etag)->get('/tr/raviler/id/42');
        $res304->assertStatus(304);
        $this->assertSame(0, $sqlCount);

        // 3. Tombstoned/withdrawn entity -> 410 Gone
        $store->switchHeadMonotonic('person', 99, 'tr', 'person_detail', 2, 'tombstone', '');
        $this->get('/tr/raviler/id/99')->assertStatus(410);

        // 4. Invalid verse/scope -> 422; /api/v1/* -> 404
        $this->get('/tr/kuran/fatiha/0')->assertStatus(422);
        $this->get('/tr/kuran/fatiha/hadisler/kapsam/uydurma')->assertStatus(422);
        $this->get('/api/v1/hadiths')->assertStatus(404);

        // 5. Invalid search path -> 422 + noindex
        $badSearch = $this->get('/tr/ara/namaz/limit/999');
        $badSearch->assertStatus(422);
        $badSearch->assertHeader('X-Robots-Tag', 'noindex, follow');
    }

    public function test_markdown_docs_engine_xss_security_zero_sql_and_typesense_docs_search(): void
    {
        // 1. MarkdownRenderer XSS sanitization
        $renderer = new MarkdownRenderer;
        $rendered = $renderer->render("---\nid: test\ntitle: Safe\nstatus: published\n---\n# Heading\n<script>alert(1)</script><iframe src=\"x\"></iframe>\n[bad](javascript:alert(1))");
        $this->assertStringNotContainsString('<script', $rendered['html']);
        $this->assertStringNotContainsString('<iframe', $rendered['html']);
        $this->assertStringNotContainsString('javascript:', $rendered['html']);
        $this->assertSame('heading', $rendered['toc'][0]['anchor']);

        // 2. Build manifest from resources/docs
        /** @var DocsManifestBuilder $builder */
        $builder = app(DocsManifestBuilder::class);
        $manifest = $builder->build();
        DocumentationService::flushMemoryCache();
        $this->assertNotEmpty($manifest['build_hash']);
        $this->assertArrayHasKey('rehber/hadis-agaci', $manifest['pages']['tr']);

        // 3. Warm HTTP read -> 200, 0 SQL, ETag 304, hreflang tr+en, no Set-Cookie
        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });

        $res = $this->get('/tr/dokumantasyon/rehber/hadis-agaci');
        $res->assertStatus(200);
        $this->assertSame(0, $sqlCount);
        $this->assertEmpty($res->headers->getCookies());
        $data = $res->json();
        $this->assertSame('guide.hadith-tree', $data['id']);
        $this->assertArrayHasKey('tr', $data['hreflang']);
        $this->assertArrayHasKey('en', $data['hreflang']);

        $etag = (string) $res->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->get('/tr/dokumantasyon/rehber/hadis-agaci')->assertStatus(304);

        // 4. Path traversal & unknown slug -> 404
        $this->get('/tr/dokumantasyon/../../Project-Plan.md')->assertStatus(404);
        $this->get('/tr/dokumantasyon/non-existent-page')->assertStatus(404);

        // 5. Index docs into real Typesense docs_search_tr and search it
        /** @var TypesenseClient $tsClient */
        $tsClient = app(TypesenseClient::class);
        foreach ([1, 2] as $g) {
            try {
                $tsClient->deleteCollection("docs_search_tr_v{$g}");
            } catch (Throwable) {
            }
        }
        try {
            Redis::connection('state')->command('del', ['eh:search:gen:docs_search:tr']);
        } catch (Throwable) {
        }

        /** @var DocumentationService $docsService */
        $docsService = app(DocumentationService::class);
        $idx = $docsService->indexLocaleToTypesense('tr');
        $this->assertGreaterThanOrEqual(4, $idx['doc_count']);

        /** @var SearchService $search */
        $search = app(SearchService::class);
        $found = $search->search(new SearchQuery(locale: 'tr', term: 'isnad'), 'docs_search');
        $this->assertGreaterThanOrEqual(1, $found['found']);

        // Cleanup test docs collection
        try {
            $tsClient->deleteCollection($idx['alias']);
            $tsClient->deleteCollection($idx['collection']);
        } catch (Throwable) {
        }
    }

    public function test_sitemap_builder_zero_sql_runtime_and_seo_meta_resolver(): void
    {
        /** @var DocsManifestBuilder $docsBuilder */
        $docsBuilder = app(DocsManifestBuilder::class);
        $docsBuilder->build();
        DocumentationService::flushMemoryCache();

        /** @var SitemapBuilder $sitemapBuilder */
        $sitemapBuilder = app(SitemapBuilder::class);
        $built = $sitemapBuilder->build('https://e-hadis.net');
        $this->assertGreaterThanOrEqual(1, $built['total_urls']);

        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });

        $idxRes = $this->get('/sitemap.xml');
        $idxRes->assertStatus(200);
        $this->assertSame(0, $sqlCount);
        $this->assertStringContainsString('application/xml', (string) $idxRes->headers->get('Content-Type'));
        $this->assertStringContainsString('/sitemaps/content-1.xml', (string) $idxRes->getContent());

        $shardRes = $this->get('/sitemaps/content-1.xml');
        $shardRes->assertStatus(200);
        $this->assertSame(0, $sqlCount);
        $xml = (string) $shardRes->getContent();
        $this->assertStringContainsString('https://e-hadis.net/tr/dokumantasyon', $xml);
        $this->assertSame(0, preg_match('/<loc>[^<]*\?/', $xml));

        // Unknown shard -> 404
        $this->get('/sitemaps/content-999.xml')->assertStatus(404);

        // SeoMetaResolver: published-only hreflang + noindex detection
        $seo = new SeoMetaResolver;
        $meta = $seo->resolve('https://e-hadis.net', '/tr/kuran/fatiha', ['tr' => '/tr/kuran/fatiha', 'en' => '/en/quran/al-fatihah']);
        $this->assertSame('index, follow', $meta['robots']);
        $this->assertCount(3, $meta['alternates']); // en, tr, x-default
        $this->assertTrue($seo->shouldNoindexPath('/tr/ara/namaz'));
        $this->assertFalse($seo->shouldNoindexPath('/tr/kuran/fatiha'));
    }

    public function test_rate_limiter_429_and_trusted_proxy_anti_spoofing(): void
    {
        // 1. Untrusted REMOTE_ADDR cannot spoof IP via X-Forwarded-For / CF-Connecting-IP
        config()->set('trustedproxy.proxies', []);
        $spoofReq = Request::create('/tr/ara', 'GET', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.10',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
            'HTTP_CF_CONNECTING_IP' => '5.6.7.8',
        ]);
        $this->assertSame('198.51.100.10', RouteRateLimiter::resolveClientIp($spoofReq));

        // 2. Trusted proxy CIDR allows CF-Connecting-IP differentiation
        config()->set('trustedproxy.proxies', ['10.0.0.0/8']);
        $trustedReqA = Request::create('/tr/ara', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
        ]);
        $trustedReqB = Request::create('/tr/ara', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.2',
        ]);
        $this->assertSame('203.0.113.1', RouteRateLimiter::resolveClientIp($trustedReqA));
        $this->assertSame('203.0.113.2', RouteRateLimiter::resolveClientIp($trustedReqB));

        // 3. Enforce 429 + Retry-After + no-store on exceeded search limit (isolated client IP)
        config()->set('trustedproxy.proxies', []);
        config()->set('rate_limits.search_per_minute', 2);
        $testIp = '198.51.100.'.random_int(20, 240);

        // Two requests allowed (422 invalid path still counts against throttle)
        $this->withServerVariables(['REMOTE_ADDR' => $testIp])->get('/tr/ara/namaz/limit/999')->assertStatus(422);
        $this->withServerVariables(['REMOTE_ADDR' => $testIp])->get('/tr/ara/namaz/limit/999')->assertStatus(422);

        // Third request hits 429 with Retry-After and no-store
        $throttled = $this->withServerVariables(['REMOTE_ADDR' => $testIp])->get('/tr/ara/namaz/limit/999');
        $throttled->assertStatus(429);
        $this->assertGreaterThan(0, (int) $throttled->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $throttled->headers->get('Cache-Control'));

        // Reset limit for subsequent tests
        config()->set('rate_limits.search_per_minute', 60);
    }
}
