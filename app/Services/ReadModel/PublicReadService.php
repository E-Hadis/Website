<?php

declare(strict_types=1);

namespace App\Services\ReadModel;

use App\Services\Http\CacheHeaderPolicy;
use App\Services\Http\ResponseDelivery;
use App\Services\Slug\RedirectResolver;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Unified zero-SQL warm-path reader for all public routes (TASK-0506).
 * Resolves localized slugs -> 301/410/404 -> pre-serialized Redis read-model bytes -> ResponseDelivery (ETag/304).
 */
final class PublicReadService
{
    public function __construct(
        private readonly RedirectResolver $redirectResolver,
        private readonly ReadModelStore $readModelStore,
        private readonly ResponseDelivery $delivery,
    ) {}

    /**
     * @param  array<string, string>  $extraHeaders
     */
    public function resolveAndServe(
        Request $request,
        string $locale,
        string $slugEntityType,
        string $rawSlug,
        string $projectionKind = 'detail',
        ?string $suffix = null,
        array $extraHeaders = [],
    ): Response {
        $resolved = $this->redirectResolver->resolve($locale, $slugEntityType, $rawSlug, $suffix);
        $status = $resolved['status'];

        if ($status === 301 && isset($resolved['location'])) {
            return $this->delivery->noBody(301, CacheHeaderPolicy::publicDefault(300, 3600), [
                'Location' => $resolved['location'],
            ]);
        }

        if ($status === 410) {
            return $this->delivery->noBody(410, CacheHeaderPolicy::privateNoStore());
        }

        if ($status !== 200 || ! isset($resolved['entity_id'])) {
            return $this->delivery->noBody(404, CacheHeaderPolicy::privateNoStore());
        }

        return $this->serveByEntityId($request, $locale, $slugEntityType, (string) $resolved['entity_id'], $projectionKind, $extraHeaders);
    }

    /**
     * @param  array<string, string>  $extraHeaders
     */
    public function serveByEntityId(
        Request $request,
        string $locale,
        string $entityType,
        string $entityId,
        string $projectionKind = 'detail',
        array $extraHeaders = [],
    ): Response {
        try {
            $payload = $this->readModelStore->getPreSerialized($entityType, $entityId, strtolower($locale), $projectionKind);
        } catch (Throwable) {
            return $this->delivery->noBody(503, CacheHeaderPolicy::privateNoStore(), [
                'Retry-After' => '5',
            ]);
        }

        if ($payload->status === ReadModelPayload::STATUS_TOMBSTONE || $payload->isWithdrawn) {
            return $this->delivery->noBody(410, CacheHeaderPolicy::privateNoStore());
        }

        if (! $payload->isHit()) {
            return $this->delivery->noBody(404, CacheHeaderPolicy::privateNoStore());
        }

        $headers = array_merge([
            'Vary' => 'Accept-Encoding, X-Inertia',
        ], $extraHeaders);

        return $this->delivery->cachedBytes(
            request: $request,
            payload: $payload,
            policy: CacheHeaderPolicy::publicDefault(),
            contentType: 'application/json; charset=utf-8',
            headers: $headers,
        );
    }
}
