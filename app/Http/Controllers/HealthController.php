<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()
            ->json([
                'status' => 'ok',
                'service' => 'e-hadis',
            ], 200)
            ->header('Cache-Control', 'private, no-store');
    }

    public function ready(): JsonResponse
    {
        $checks = [];

        $checks['pgsql'] = $this->checkDatabase('pgsql');
        $checks['pgsql_direct'] = $this->checkDatabase('pgsql_direct');
        $checks['redis_cache'] = $this->checkRedis('cache');
        $checks['redis_queue'] = $this->checkRedis('queue');
        $checks['redis_state'] = $this->checkRedis('state');
        $checks['typesense'] = $this->checkHttp(
            sprintf(
                '%s://%s:%d/health',
                config('search.typesense.protocol', 'http'),
                config('search.typesense.host', 'typesense'),
                (int) config('search.typesense.port', 8108),
            )
        );
        $checks['shared_storage'] = $this->checkSharedStorage();

        $allOk = ! in_array(false, array_column($checks, 'ok'), true);

        return response()
            ->json([
                'status' => $allOk ? 'ready' : 'degraded',
                'checks' => $checks,
            ], $allOk ? 200 : 503)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function checkDatabase(string $connection): array
    {
        try {
            DB::connection($connection)->selectOne('SELECT 1 AS ok');

            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function checkRedis(string $connection): array
    {
        try {
            $pong = Redis::connection($connection)->ping();

            return ['ok' => $pong === true || str_contains((string) $pong, 'PONG')];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, path?: string, error?: string}
     */
    private function checkSharedStorage(): array
    {
        $path = storage_path('app/shared');

        try {
            if (! is_dir($path) && ! mkdir($path, 0775, true) && ! is_dir($path)) {
                return ['ok' => false, 'error' => 'shared storage directory could not be created'];
            }

            return ['ok' => is_writable($path), 'path' => $path];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, status?: int, error?: string}
     */
    private function checkHttp(string $url): array
    {
        try {
            $response = Http::timeout(2)->get($url);

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
