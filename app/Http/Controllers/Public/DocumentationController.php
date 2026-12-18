<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Documentation\DocumentationService;
use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\ReadModel\ReadModelPayload;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class DocumentationController
{
    public function __construct(
        private readonly DocumentationService $docs,
        private readonly ResponseDelivery $delivery,
    ) {}

    public function show(Request $request, string $locale, ?string $slug = null): Response
    {
        $page = $this->docs->getPage($locale, $slug ?? 'index');
        if ($page === null) {
            return $this->delivery->noBody(404, CacheHeaderPolicy::privateNoStore());
        }

        if ($request->header('X-Inertia') !== null || str_contains((string) $request->header('Accept', ''), 'text/html')) {
            app()->setLocale(strtolower($locale));

            $resp = Inertia::render('Docs/Show', [
                'locale' => strtolower($locale),
                'page' => $page,
            ])->toResponse($request);
            $resp->headers->add([
                'ETag' => (string) $page['etag'],
                'Cache-Control' => 'public, max-age=300, s-maxage=3600',
                'Vary' => 'Accept-Encoding, X-Inertia',
            ]);

            return $resp;
        }

        $body = json_encode($page, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = ReadModelPayload::hit(
            body: $body,
            etag: (string) $page['etag'],
            contentDigest: (string) $page['content_hash'],
            revision: 1,
        );

        return $this->delivery->cachedBytes(
            request: $request,
            payload: $payload,
            policy: CacheHeaderPolicy::publicDefault(300, 3600),
            contentType: 'application/json; charset=utf-8',
            headers: [
                'Vary' => 'Accept-Encoding, X-Inertia',
            ],
        );
    }
}
