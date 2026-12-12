<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ContainerGuard;
use Tests\Support\MeasuredResponse;
use Tests\Support\QueryCounter;
use Tests\Support\RedisMonitor;
use Tests\Support\TypesenseSpy;
use Tests\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    /** @var array<int, string> */
    private array $trackedRedisCacheKeys = [];

    /** @var array<int, string> */
    private array $trackedRedisStateKeys = [];

    protected string $testNamespacePrefix;

    protected function setUp(): void
    {
        parent::setUp();

        ContainerGuard::assertRealServicesConfigured();
        ContainerGuard::verifyLiveHandshakes();

        $this->testNamespacePrefix = sprintf(
            'test:%s:%s:',
            str_replace('\\', '_', static::class),
            bin2hex(random_bytes(4)),
        );

        if (in_array(UsesCommittedDatabase::class, class_uses_recursive(static::class), true)) {
            /** @phpstan-ignore method.notFound */
            $this->resetCommittedDatabase();
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->trackedRedisCacheKeys !== []) {
                Redis::connection('cache')->del($this->trackedRedisCacheKeys);
                $this->trackedRedisCacheKeys = [];
            }

            if ($this->trackedRedisStateKeys !== []) {
                Redis::connection('state')->del($this->trackedRedisStateKeys);
                $this->trackedRedisStateKeys = [];
            }
        } finally {
            DB::disconnect('pgsql');
            DB::disconnect('pgsql_direct');
            parent::tearDown();
        }
    }

    protected function scopedCacheKey(string $suffix): string
    {
        $key = $this->testNamespacePrefix.$suffix;
        $this->trackedRedisCacheKeys[] = $key;

        return $key;
    }

    protected function scopedStateKey(string $suffix): string
    {
        $key = $this->testNamespacePrefix.$suffix;
        $this->trackedRedisStateKeys[] = $key;

        return $key;
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function getWithCounters(string $uri, array $headers = []): MeasuredResponse
    {
        $response = null;
        $sqlReport = null;
        $redisReport = null;

        $typesenseReport = TypesenseSpy::measure(function () use ($uri, $headers, &$response, &$sqlReport, &$redisReport): void {
            $redisReport = RedisMonitor::measure(function () use ($uri, $headers, &$response, &$sqlReport): void {
                $sqlReport = QueryCounter::measure(function () use ($uri, $headers, &$response): void {
                    $response = $this->get($uri, $headers);
                });
            });
        });

        assert($response !== null);
        assert($sqlReport !== null);
        assert($redisReport !== null);

        return new MeasuredResponse($response, $sqlReport, $redisReport, $typesenseReport);
    }

    /**
     * Captures streamed/chunked response chunks with elapsed millisecond timestamps.
     *
     * @return array<int, array{chunk: string, elapsed_ms: float}>
     */
    protected function readStreamChunks(Response $response): array
    {
        $chunks = [];
        $start = microtime(true);

        ob_start(function (string $buffer) use (&$chunks, $start): string {
            if ($buffer !== '') {
                $chunks[] = [
                    'chunk' => $buffer,
                    'elapsed_ms' => round((microtime(true) - $start) * 1000, 3),
                ];
            }

            return '';
        }, 1);

        try {
            $response->sendContent();
        } finally {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        return $chunks;
    }
}
