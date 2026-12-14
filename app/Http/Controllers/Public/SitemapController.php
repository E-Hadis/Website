<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\Seo\SitemapBuilder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SitemapController
{
    public function __construct(
        private readonly SitemapBuilder $builder,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function index(Request $request): Response
    {
        return $this->serveXml($request, 'index');
    }

    public function shard(Request $request, string $shard): Response
    {
        return $this->serveXml($request, $shard);
    }

    private function serveXml(Request $request, string $name): Response
    {
        $xml = $this->builder->getXml($name);
        if ($xml === null) {
            return $this->delivery->noBody(404, CacheHeaderPolicy::privateNoStore());
        }

        $digest = hash('sha256', $xml);
        $payload = ReadModelPayload::hit(
            body: $xml,
            etag: '"sm-'.substr($digest, 0, 16).'"',
            contentDigest: $digest,
            revision: 1,
        );

        return $this->delivery->cachedBytes(
            request: $request,
            payload: $payload,
            policy: CacheHeaderPolicy::publicDefault(300, 3600),
            contentType: 'application/xml; charset=utf-8',
        );
    }
}
