<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Services\ReadModel\ReadModelPayload;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\StreamedEvent;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ResponseDelivery
{
    /**
     * Serve pre-serialized immutable bytes from Redis without PHP JSON decoding or encoding.
     *
     * @param  array<string, string>  $headers
     */
    public function cachedBytes(
        Request $request,
        ReadModelPayload $payload,
        ?CacheHeaderPolicy $policy = null,
        string $contentType = 'application/json; charset=utf-8',
        array $headers = [],
    ): Response {
        $effectivePolicy = $policy ?? CacheHeaderPolicy::publicDefault();

        if (! $payload->isHit()) {
            return $this->noBody(404, CacheHeaderPolicy::privateNoStore(), $headers);
        }

        $etag = $this->normalizeStrongEtag($payload->etag);
        $baseHeaders = array_merge($effectivePolicy->toHeaders(), [
            'Content-Type' => $contentType,
            'ETag' => $etag,
            'X-Delivery-Mode' => DeliveryMode::CachedBytes->value,
        ], $headers);

        if ($this->matchesIfNoneMatch($request, $etag)) {
            return $this->noBody(304, $effectivePolicy, [
                'ETag' => $etag,
            ]);
        }

        if ($request->isMethod('HEAD')) {
            $headHeaders = $baseHeaders;
            unset($headHeaders['X-Delivery-Mode']);

            return $this->noBody(200, $effectivePolicy, array_merge($headHeaders, [
                'Content-Length' => (string) strlen($payload->body),
            ]));
        }

        return response($payload->body, 200, array_merge($baseHeaders, [
            'Content-Length' => (string) strlen($payload->body),
        ]));
    }

    /**
     * Stream progressive HTML chunks without buffering the entire response in RAM.
     *
     * @param  Closure(): iterable<int, string>  $generator
     * @param  array<string, string>  $headers
     */
    public function streamHtml(
        Request $request,
        Closure $generator,
        ?CacheHeaderPolicy $policy = null,
        ?string $weakEtag = null,
        int $status = 200,
        array $headers = [],
    ): Response {
        $effectivePolicy = $policy ?? CacheHeaderPolicy::publicDefault();
        $normalizedWeak = $weakEtag !== null ? $this->normalizeWeakEtag($weakEtag) : null;

        if ($normalizedWeak !== null && $this->matchesIfNoneMatch($request, $normalizedWeak)) {
            return $this->noBody(304, $effectivePolicy, [
                'ETag' => $normalizedWeak,
            ]);
        }

        $responseHeaders = array_merge($effectivePolicy->toHeaders(), [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Accel-Buffering' => 'no',
            'X-Delivery-Mode' => DeliveryMode::StreamHtml->value,
        ], $normalizedWeak !== null ? ['ETag' => $normalizedWeak] : [], $headers);

        if ($request->isMethod('HEAD')) {
            $headHeaders = $responseHeaders;
            unset($headHeaders['X-Delivery-Mode']);

            return $this->noBody($status, $effectivePolicy, $headHeaders);
        }

        return response()->stream(function () use ($generator): void {
            foreach ($generator() as $chunk) {
                if (connection_aborted() !== 0) {
                    break;
                }

                echo $chunk;
                $this->flushChunk();
            }
        }, $status, $responseHeaders);
    }

    /**
     * Stream structured JSON collections via Laravel's native streamJson().
     *
     * @param  Closure(): iterable<string, mixed>  $generator
     * @param  array<string, string>  $headers
     */
    public function streamJson(
        Request $request,
        Closure $generator,
        ?CacheHeaderPolicy $policy = null,
        ?string $weakEtag = null,
        int $status = 200,
        array $headers = [],
    ): Response {
        $effectivePolicy = $policy ?? CacheHeaderPolicy::publicDefault();
        $normalizedWeak = $weakEtag !== null ? $this->normalizeWeakEtag($weakEtag) : null;

        if ($normalizedWeak !== null && $this->matchesIfNoneMatch($request, $normalizedWeak)) {
            return $this->noBody(304, $effectivePolicy, [
                'ETag' => $normalizedWeak,
                'X-Delivery-Mode' => DeliveryMode::StreamJson->value,
            ]);
        }

        $responseHeaders = array_merge($effectivePolicy->toHeaders(), [
            'X-Accel-Buffering' => 'no',
            'X-Delivery-Mode' => DeliveryMode::StreamJson->value,
        ], $normalizedWeak !== null ? ['ETag' => $normalizedWeak] : [], $headers);

        if ($request->isMethod('HEAD')) {
            return $this->noBody($status, $effectivePolicy, $responseHeaders);
        }

        return response()->streamJson($generator(), $status, $responseHeaders, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Stream newline-delimited JSON with explicit terminal completion or error record.
     *
     * @param  Closure(): iterable<int|string, mixed>|iterable<int|string, mixed>  $items
     * @param  array<string, string>  $headers
     */
    public function ndjson(
        Request $request,
        Closure|iterable $items,
        ?CacheHeaderPolicy $policy = null,
        ?string $weakEtag = null,
        int $status = 200,
        array $headers = [],
    ): Response {
        $effectivePolicy = $policy ?? CacheHeaderPolicy::publicDefault();
        $normalizedWeak = $weakEtag !== null ? $this->normalizeWeakEtag($weakEtag) : null;

        if ($normalizedWeak !== null && $this->matchesIfNoneMatch($request, $normalizedWeak)) {
            return $this->noBody(304, $effectivePolicy, [
                'ETag' => $normalizedWeak,
                'X-Delivery-Mode' => DeliveryMode::Ndjson->value,
            ]);
        }

        $responseHeaders = array_merge($effectivePolicy->toHeaders(), [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'X-Accel-Buffering' => 'no',
            'X-Delivery-Mode' => DeliveryMode::Ndjson->value,
        ], $normalizedWeak !== null ? ['ETag' => $normalizedWeak] : [], $headers);

        if ($request->isMethod('HEAD')) {
            return $this->noBody($status, $effectivePolicy, $responseHeaders);
        }

        return response()->stream(function () use ($items): void {
            $iterable = $items instanceof Closure ? $items() : $items;

            try {
                foreach ($iterable as $item) {
                    if (connection_aborted() !== 0) {
                        return;
                    }

                    echo json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                    $this->flushChunk();
                }

                if (connection_aborted() === 0) {
                    echo json_encode(['_meta' => ['status' => 'completed']], JSON_THROW_ON_ERROR)."\n";
                    $this->flushChunk();
                }
            } catch (Throwable $e) {
                Log::error('NDJSON stream aborted due to runtime exception.', [
                    'error' => $e->getMessage(),
                ]);

                if (connection_aborted() === 0) {
                    echo json_encode([
                        '_meta' => [
                            'status' => 'error',
                            'message' => 'Stream terminated prematurely.',
                        ],
                    ], JSON_THROW_ON_ERROR)."\n";
                    $this->flushChunk();
                }
            }
        }, $status, $responseHeaders);
    }

    /**
     * Server-Sent Events via Laravel 13 eventStream(); strictly private, no-store with bounded duration.
     *
     * @param  Closure(?string): iterable<int, StreamedEvent|array{event?: string, data: mixed, id?: string}>  $events
     * @param  array<string, string>  $headers
     */
    public function sse(
        Request $request,
        Closure $events,
        int $maxDurationSeconds = 30,
        array $headers = [],
    ): StreamedResponse {
        $lastEventId = $request->header('Last-Event-ID');
        $lastId = is_string($lastEventId) && $lastEventId !== '' ? $lastEventId : null;
        $deadline = microtime(true) + max(1, $maxDurationSeconds);

        $responseHeaders = array_merge(CacheHeaderPolicy::privateNoStore()->toHeaders(), [
            'X-Accel-Buffering' => 'no',
            'X-Delivery-Mode' => DeliveryMode::Sse->value,
        ], $headers);

        $response = response()->eventStream(function () use ($events, $lastId, $deadline): iterable {
            foreach ($events($lastId) as $item) {
                if (connection_aborted() !== 0 || microtime(true) >= $deadline) {
                    break;
                }

                if ($item instanceof StreamedEvent) {
                    yield $item;
                } else {
                    $eventName = isset($item['event']) ? (string) $item['event'] : 'update';
                    $payload = is_string($item['data'])
                        ? $item['data']
                        : json_encode($item['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

                    yield new StreamedEvent($eventName, $payload);
                }
            }
        }, $responseHeaders, null);

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Direct object storage/CDN media redirect so PHP workers never proxy audio/file bytes.
     *
     * @param  array<string, string>  $headers
     */
    public function mediaRange(
        string $targetUrl,
        ?CacheHeaderPolicy $policy = null,
        int $redirectStatus = 302,
        array $headers = [],
    ): Response {
        $effectivePolicy = $policy ?? CacheHeaderPolicy::publicSwr(300, 3600, 300);

        return $this->noBody($redirectStatus, $effectivePolicy, array_merge([
            'Location' => $targetUrl,
            'Accept-Ranges' => 'bytes',
            'X-Delivery-Mode' => DeliveryMode::MediaRange->value,
        ], $headers));
    }

    /**
     * Empty-body HTTP semantics (204, 304, 301/302, 425, HEAD) without creating any stream.
     *
     * @param  array<string, string>  $headers
     */
    public function noBody(
        int $status = 204,
        ?CacheHeaderPolicy $policy = null,
        array $headers = [],
    ): Response {
        $effectivePolicy = $status >= 400
            ? CacheHeaderPolicy::privateNoStore()
            : ($policy ?? CacheHeaderPolicy::privateNoStore());

        $merged = array_merge(
            $effectivePolicy->toHeaders(),
            ['X-Delivery-Mode' => DeliveryMode::NoBody->value],
            $headers,
        );

        $response = new Response('', $status, $merged);
        if (in_array($status, [204, 304], true)) {
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    public function matchesIfNoneMatch(Request $request, string $targetEtag): bool
    {
        if (! $request->isMethodCacheable()) {
            return false;
        }

        $header = $request->headers->get('If-None-Match');
        if (! is_string($header) || trim($header) === '') {
            return false;
        }

        $trimmed = trim($header);
        if ($trimmed === '*') {
            return true;
        }

        $normalizedTarget = $this->stripWeakPrefix($targetEtag);

        foreach ($this->splitEtagHeader($trimmed) as $candidate) {
            if ($candidate === '*') {
                return true;
            }

            if ($this->stripWeakPrefix($candidate) === $normalizedTarget) {
                return true;
            }
        }

        return false;
    }

    private function normalizeStrongEtag(string $raw): string
    {
        $stripped = $this->stripWeakPrefix($raw);
        if (str_starts_with($stripped, '"') && str_ends_with($stripped, '"')) {
            return $stripped;
        }

        return '"'.trim($stripped, '"').'"';
    }

    private function normalizeWeakEtag(string $raw): string
    {
        $stripped = $this->stripWeakPrefix($raw);
        if (! str_starts_with($stripped, '"') || ! str_ends_with($stripped, '"')) {
            $stripped = '"'.trim($stripped, '"').'"';
        }

        return 'W/'.$stripped;
    }

    private function stripWeakPrefix(string $etag): string
    {
        $trimmed = trim($etag);
        if (str_starts_with($trimmed, 'W/') || str_starts_with($trimmed, 'w/')) {
            return trim(substr($trimmed, 2));
        }

        return $trimmed;
    }

    /**
     * @return list<string>
     */
    private function splitEtagHeader(string $header): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $length = strlen($header);

        for ($i = 0; $i < $length; $i++) {
            $ch = $header[$i];
            if ($ch === '"') {
                $inQuotes = ! $inQuotes;
            }

            if ($ch === ',' && ! $inQuotes) {
                $item = trim($current);
                if ($item !== '') {
                    $parts[] = $item;
                }
                $current = '';

                continue;
            }

            $current .= $ch;
        }

        $tail = trim($current);
        if ($tail !== '') {
            $parts[] = $tail;
        }

        return $parts;
    }

    private function flushChunk(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
