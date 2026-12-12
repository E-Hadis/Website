<?php

declare(strict_types=1);

namespace Tests\Integration\WriteDrivenCache;

use App\Models\Person;
use App\Services\ReadModel\CacheBackendUnavailableException;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

final class RedisOutageAndRecoveryTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();
        Redis::connection('cache')->command('flushdb');
        Redis::connection('state')->command('del', [[CacheKey::head('person', 1, 'global', 'detail')]]);
    }

    public function test_redis_outage_circuit_breaker_dead_letter_reconcile_and_eviction_recovery(): void
    {
        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Circuit Breaker Scholar',
            'identity_state' => 'verified',
        ]);

        $origHost = config('database.redis.cache.host');
        $origPort = config('database.redis.cache.port');
        $origPersistent = config('database.redis.options.persistent');

        config([
            'database.redis.options.persistent' => false,
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.cache.port' => 63999,
            'database.redis.cache.max_retries' => 0,
            'read_models.outbox.max_attempts' => 2,
            'read_models.circuit_breaker.failure_threshold' => 2,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $breaker = app(RedisCircuitBreaker::class);
        $breaker->reset();

        /** @var ProjectionWorker $worker */
        $worker = app(ProjectionWorker::class);
        /** @var ReadModelStore $store */
        $store = app(ReadModelStore::class);

        try {
            $worker->runOnce();
            $this->assertSame('failed', DB::table('outbox_sink_states')->where('sink_name', 'redis')->value('state'));

            // Re-arm failed redis sink and force retry past max_attempts -> dead_letter & circuit breaker open.
            DB::table('outbox_sink_states')
                ->where('sink_name', 'redis')
                ->update(['next_retry_at' => now()->subSecond()]);

            $worker->runOnce();
            $this->assertSame('dead_letter', DB::table('outbox_sink_states')->where('sink_name', 'redis')->value('state'));
            $this->assertTrue($breaker->isOpen('cache'));

            // Reader sees controlled CacheBackendUnavailableException (never unbounded PG canonical JOIN).
            try {
                $store->getPreSerialized('person', $person->id, 'global', 'detail');
                $this->fail('Expected CacheBackendUnavailableException when circuit breaker is open.');
            } catch (CacheBackendUnavailableException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            config([
                'database.redis.options.persistent' => $origPersistent,
                'database.redis.cache.host' => $origHost,
                'database.redis.cache.port' => $origPort,
                'database.redis.cache.max_retries' => 3,
                'read_models.outbox.max_attempts' => 5,
                'read_models.circuit_breaker.failure_threshold' => 5,
            ]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstances();
            $breaker->reset();
        }

        // Reconcile recovers from dead_letter automatically once Redis returns.
        $this->assertSame(0, Artisan::call('ehadis:reconcile', ['--include-dead-letter' => true]));
        $this->assertSame('acked', DB::table('outbox_sink_states')->where('sink_name', 'redis')->value('state'));
        $this->assertTrue($store->atomicReadFull('person', $person->id, 'global', 'detail')->isHit());

        // Evict redis-cache (preserving queue/state) and verify 10 concurrent single-flight readers recover cleanly.
        Redis::connection('queue')->command('set', ['eh:test:faz1_q_guard', 'intact']);
        Redis::connection('cache')->command('flushdb');
        $this->assertSame('intact', Redis::connection('queue')->command('get', ['eh:test:faz1_q_guard']));
        Redis::connection('queue')->command('del', [['eh:test:faz1_q_guard']]);

        $script = sprintf(<<<'PHP'
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$p = app(App\Services\ReadModel\ReadModelStore::class)->getPreSerialized('person', %d, 'global', 'detail');
echo $p->status;
PHP, $person->id);

        $procs = [];
        $pipesList = [];
        for ($c = 0; $c < 10; $c++) {
            $proc = proc_open(['php', '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        $statuses = [];
        foreach ($procs as $idx => $proc) {
            $out = stream_get_contents($pipesList[$idx][1]);
            $err = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $code = proc_close($proc);
            $this->assertSame(0, $code, "Concurrent reader {$idx} failed: {$err}");
            $statuses[] = trim((string) $out);
        }

        $this->assertSame(array_fill(0, 10, ReadModelPayload::STATUS_HIT), $statuses);
    }
}
