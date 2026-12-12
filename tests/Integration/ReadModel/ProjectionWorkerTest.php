<?php

declare(strict_types=1);

namespace Tests\Integration\ReadModel;

use App\Models\DataSource;
use App\Models\License;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkEdition;
use App\Services\ContributorService;
use App\Services\ReadModel\CacheKey;
use App\Services\ReadModel\ProjectionMetrics;
use App\Services\ReadModel\ProjectionTarget;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use App\Services\ReadModel\RedisCircuitBreaker;
use Database\Seeders\ContributorRoleSeeder;
use Database\Seeders\LicenseSeeder;
use Database\Seeders\LocaleSeeder;
use Database\Seeders\PersonRoleTypeSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;
use Tests\Support\QueryCounter;

final class ProjectionWorkerTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetCommittedDatabase();

        app(RedisCircuitBreaker::class)->reset();
        app(ProjectionMetrics::class)->reset();

        $stateKeys = [];
        $cacheKeys = [];

        foreach ([
            ['dict', 1, 'global', 'locales'],
            ['dict', 2, 'global', 'licenses'],
        ] as [$type, $id, $locale, $kind]) {
            $stateKeys[] = CacheKey::head($type, $id, $locale, $kind);
            $cacheKeys[] = CacheKey::headCache($type, $id, $locale, $kind);
            $cacheKeys[] = CacheKey::negative($type, $id, $locale, $kind);
        }

        foreach (['person', 'work', 'data_source'] as $type) {
            for ($id = 1; $id <= 25; $id++) {
                $stateKeys[] = CacheKey::head($type, $id, 'global', 'detail');
                $cacheKeys[] = CacheKey::headCache($type, $id, 'global', 'detail');
                $cacheKeys[] = CacheKey::negative($type, $id, 'global', 'detail');
                for ($rev = 1; $rev <= 5; $rev++) {
                    $cacheKeys[] = CacheKey::payload($type, $id, 'global', 'detail', $rev);
                }
            }
        }

        Redis::connection('state')->command('del', [$stateKeys]);
        Redis::connection('cache')->command('del', [$cacheKeys]);
    }

    public function test_canonical_writes_auto_warm_redis_without_http_requests_across_phase1_domains(): void
    {
        (new LocaleSeeder)->run();
        (new LicenseSeeder)->run();
        (new PersonRoleTypeSeeder)->run();
        (new ContributorRoleSeeder)->run();

        $ccBy = License::query()->where('code', 'CC-BY-4.0')->firstOrFail();

        $source = DataSource::query()->create([
            'key' => 'hadith-kg',
            'name' => 'Hadith-KG',
            'provider' => 'GitHub',
            'license_id' => $ccBy->id,
            'trust_status' => 'approved',
        ]);

        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'canonical_name_ar' => 'محمد بن إسماعيل البخاري',
            'display_name_fallback' => 'Imam al-Bukhari',
            'identity_state' => 'verified',
        ]);

        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Al-Jami al-Sahih',
            'work_type' => 'hadith_collection',
            'publication_state' => 'published',
        ]);

        $edition = WorkEdition::query()->create([
            'public_id' => (string) Str::uuid(),
            'work_id' => $work->id,
            'edition_label' => 'Bulaq Print',
            'publisher' => 'Bulaq',
            'publication_year' => 1893,
            'state' => 'published',
        ]);

        /** @var ContributorService $contributors */
        $contributors = app(ContributorService::class);
        $contributors->assignWorkAuthor($work, $person, 'author', 1, 'al-Bukhari', null, 'verified');
        $contributors->assignEditionContributor($edition, $person, 'editor', 1, 'Edition Checker', null, 'verified');

        // Single-pass outbox worker run without any HTTP reader request or manual cache:warm.
        $exitCode = Artisan::call('ehadis:projection:work', ['--once' => true]);
        $this->assertSame(0, $exitCode);

        $store = app(ReadModelStore::class);

        $readQueries = QueryCounter::measure(function () use ($store, $source, $person, $work): void {
            $localesPayload = $store->atomicReadFull('dict', 1, 'global', 'locales');
            $this->assertTrue($localesPayload->isHit());
            $this->assertStringContainsString('"code":"ar"', $localesPayload->body);

            $licensesPayload = $store->atomicReadFull('dict', 2, 'global', 'licenses');
            $this->assertTrue($licensesPayload->isHit());
            $this->assertStringContainsString('CC-BY-4.0', $licensesPayload->body);

            $sourcePayload = $store->atomicReadFull('data_source', $source->id, 'global', 'detail');
            $this->assertTrue($sourcePayload->isHit());
            $this->assertStringContainsString('Hadith-KG', $sourcePayload->body);

            $personPayload = $store->atomicReadFull('person', $person->id, 'global', 'detail');
            $this->assertTrue($personPayload->isHit());
            $this->assertStringContainsString('Imam al-Bukhari', $personPayload->body);

            $workPayload = $store->atomicReadFull('work', $work->id, 'global', 'detail');
            $this->assertTrue($workPayload->isHit());
            $this->assertStringContainsString('Al-Jami al-Sahih', $workPayload->body);
            $this->assertStringContainsString('Bulaq Print', $workPayload->body);
            $this->assertStringContainsString('Edition Checker', $workPayload->body);
        });

        $readQueries->assertZeroSql();
    }

    public function test_publish_gate_dependency_cascade_digest_dedup_and_withdrawal_tombstone(): void
    {
        $ccBy = License::query()->create([
            'code' => 'TEST-LIC-1',
            'name' => 'Initial License Name',
            'attribution_required' => true,
        ]);

        // Unapproved/unverified/draft records produce outbox events but MUST NOT leak into snapshots or Redis.
        $pendingSource = DataSource::query()->create([
            'key' => 'pending-src',
            'name' => 'Secret Pending Source',
            'license_id' => $ccBy->id,
            'trust_status' => 'pending_review',
        ]);
        $unverifiedPerson = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Unverified Person',
            'identity_state' => 'unverified',
        ]);
        $draftWork = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Secret Draft Work',
            'publication_state' => 'draft',
        ]);

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $this->assertSame(0, DB::table('read_model_heads')->where('entity_type', 'data_source')->count());
        $this->assertSame(0, DB::table('read_model_heads')->where('entity_type', 'person')->count());
        $this->assertSame(0, DB::table('read_model_heads')->where('entity_type', 'work')->count());

        $store = app(ReadModelStore::class);
        $this->assertTrue($store->atomicReadFull('data_source', $pendingSource->id, 'global', 'detail')->isMiss());
        $this->assertTrue($store->atomicReadFull('person', $unverifiedPerson->id, 'global', 'detail')->isMiss());
        $this->assertTrue($store->atomicReadFull('work', $draftWork->id, 'global', 'detail')->isMiss());

        // Approving source + verifying person + publishing work publishes snapshots & Redis heads.
        $pendingSource->update(['trust_status' => 'approved']);
        $unverifiedPerson->update(['identity_state' => 'verified']);
        $draftWork->update(['publication_state' => 'published']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $dsPayload1 = $store->atomicReadFull('data_source', $pendingSource->id, 'global', 'detail');
        $this->assertTrue($dsPayload1->isHit());
        $this->assertSame(1, $dsPayload1->revision);
        $this->assertStringContainsString('Initial License Name', $dsPayload1->body);

        // Dependency propagation: updating License must automatically rebuild dependent approved DataSource!
        $ccBy->update(['name' => 'Renamed License V2']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $dsPayload2 = $store->atomicReadFull('data_source', $pendingSource->id, 'global', 'detail');
        $this->assertTrue($dsPayload2->isHit());
        $this->assertSame(2, $dsPayload2->revision);
        $this->assertStringContainsString('Renamed License V2', $dsPayload2->body);

        // Unchanged digest: touching updated_at on approved DataSource without payload change must NOT create rev 3.
        DB::connection('pgsql')->table('data_sources')
            ->where('id', $pendingSource->id)
            ->update(['updated_at' => now()]);
        Artisan::call('ehadis:projection:work', ['--once' => true]);
        $this->assertSame(2, (int) DB::table('read_model_heads')
            ->where('entity_type', 'data_source')
            ->where('entity_id', $pendingSource->id)
            ->value('published_revision'));

        // Withdrawal creates tombstone revision and blocks stale cached payload from atomicReadFull.
        $draftWork->update(['publication_state' => 'withdrawn']);
        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $workHead = DB::table('read_model_heads')
            ->where('entity_type', 'work')
            ->where('entity_id', $draftWork->id)
            ->first();
        $this->assertNotNull($workHead);
        $this->assertSame('withdrawn', $workHead->status);

        $afterWithdraw = $store->atomicReadFull('work', $draftWork->id, 'global', 'detail');
        $this->assertTrue($afterWithdraw->isWithdrawn());
        $this->assertSame('', $afterWithdraw->body);
    }

    public function test_large_payload_uses_shared_storage_and_recovers_after_cache_flush(): void
    {
        config(['read_models.snapshot_inline_max_bytes' => 1024]);

        $work = Work::query()->create([
            'public_id' => (string) Str::uuid(),
            'original_title' => 'Large Sahih '.str_repeat('X', 2000),
            'publication_state' => 'published',
        ]);

        Artisan::call('ehadis:projection:work', ['--once' => true]);

        $snapshot = DB::table('read_model_snapshots')
            ->where('entity_type', 'work')
            ->where('entity_id', $work->id)
            ->first();
        $this->assertNotNull($snapshot);
        $this->assertStringStartsWith('disk://snapshots/work/', (string) $snapshot->body_or_uri);

        $relPath = substr((string) $snapshot->body_or_uri, strlen('disk://'));
        $this->assertTrue(Storage::disk('shared')->exists($relPath));

        // Evict Redis cache completely and recover via real DatabaseSnapshotRecovery (zero canonical JOINs).
        Redis::connection('cache')->command('flushdb');

        $store = app(ReadModelStore::class);
        $report = QueryCounter::measure(fn (): ReadModelPayload => $store->getPreSerialized('work', $work->id, 'global', 'detail'));

        /** @var ReadModelPayload $recovered */
        $recovered = $report->result();
        $this->assertTrue($recovered->isHit());
        $this->assertStringContainsString('Large Sahih', $recovered->body);

        foreach ($report->queries() as $query) {
            $sql = strtolower($query['sql']);
            $this->assertStringNotContainsString('join "works"', $sql);
            $this->assertStringNotContainsString('from "works"', $sql);
        }

        Storage::disk('shared')->delete($relPath);
        config(['read_models.snapshot_inline_max_bytes' => 65536]);
    }

    public function test_parallel_skip_locked_workers_process_batch_without_conflict(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            Person::query()->create([
                'public_id' => (string) Str::uuid(),
                'display_name_fallback' => "Scholar {$i}",
                'identity_state' => 'verified',
            ]);
        }

        $procs = [];
        $pipesList = [];
        for ($w = 0; $w < 2; $w++) {
            $proc = proc_open(
                ['php', 'artisan', 'ehadis:projection:work', '--once', '--batch=5'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path()
            );
            $this->assertIsResource($proc);
            fclose($pipes[0]);
            $procs[] = $proc;
            $pipesList[] = $pipes;
        }

        foreach ($procs as $idx => $proc) {
            $stderr = stream_get_contents($pipesList[$idx][2]);
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $code = proc_close($proc);
            $this->assertSame(0, $code, "Parallel projection worker {$idx} failed: {$stderr}");
        }

        $this->assertSame(0, DB::table('outbox_events')->whereNull('processed_at')->count());
        $this->assertSame(10, DB::table('read_model_heads')->where('entity_type', 'person')->where('projection_kind', 'detail')->where('status', 'published')->count());
        $this->assertSame(10, DB::table('read_model_heads')->where('entity_type', 'person')->where('projection_kind', 'urls')->where('status', 'published')->count());
    }

    public function test_redis_outage_retries_then_dead_letters_and_reconcile_recovers_with_safe_warm(): void
    {
        $person = Person::query()->create([
            'public_id' => (string) Str::uuid(),
            'display_name_fallback' => 'Outage Recovery Scholar',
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
            'read_models.circuit_breaker.failure_threshold' => 5,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();
        app(RedisCircuitBreaker::class)->reset();

        /** @var ProjectionWorker $worker */
        $worker = app(ProjectionWorker::class);

        try {
            $worker->runOnce();

            // Snapshot sink must be acked immediately while redis sink enters failed/retry state.
            $snapshotSink = DB::table('outbox_sink_states')
                ->where('sink_name', 'snapshot')
                ->first();
            $redisSink = DB::table('outbox_sink_states')
                ->where('sink_name', 'redis')
                ->first();

            $this->assertNotNull($snapshotSink);
            $this->assertNotNull($redisSink);
            $this->assertSame('acked', $snapshotSink->state);
            $this->assertSame('failed', $redisSink->state);
            $this->assertSame(1, $redisSink->attempts);
            $this->assertNotNull($redisSink->next_retry_at);

            // Force retry timer due and exceed max_attempts -> dead_letter.
            DB::table('outbox_sink_states')
                ->where('id', $redisSink->id)
                ->update(['next_retry_at' => now()->subSecond()]);

            $worker->runOnce();

            $afterSecondAttempt = DB::table('outbox_sink_states')->where('id', $redisSink->id)->first();
            $this->assertNotNull($afterSecondAttempt);
            $this->assertSame('dead_letter', $afterSecondAttempt->state);
            $this->assertSame(2, $afterSecondAttempt->attempts);
        } finally {
            config([
                'database.redis.options.persistent' => $origPersistent,
                'database.redis.cache.host' => $origHost,
                'database.redis.cache.port' => $origPort,
                'database.redis.cache.max_retries' => 3,
                'read_models.outbox.max_attempts' => 5,
            ]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstances();
            app(RedisCircuitBreaker::class)->reset();
        }

        // Reconcile recovers drifted Redis state and re-arms dead_letter sinks once Redis returns.
        $reconcileCode = Artisan::call('ehadis:reconcile', ['--include-dead-letter' => true]);
        $this->assertSame(0, $reconcileCode);

        $reconciledSink = DB::table('outbox_sink_states')->where('sink_name', 'redis')->first();
        $this->assertNotNull($reconciledSink);
        $this->assertSame('acked', $reconciledSink->state);

        $store = app(ReadModelStore::class);
        $hit = $store->atomicReadFull('person', $person->id, 'global', 'detail');
        $this->assertTrue($hit->isHit());
        $this->assertStringContainsString('Outage Recovery Scholar', $hit->body);

        // Maintenance warm reads ONLY read_model_heads + read_model_snapshots (0 canonical SQL).
        Redis::connection('cache')->command('flushdb');
        $warmReport = QueryCounter::measure(static fn (): int => Artisan::call('ehadis:cache:warm'));
        $this->assertSame(0, $warmReport->result());
        foreach ($warmReport->queries() as $q) {
            $sql = strtolower($q['sql']);
            $this->assertStringNotContainsString('from "persons"', $sql);
            $this->assertStringNotContainsString('from "works"', $sql);
        }

        $warmed = $store->atomicReadFull('person', $person->id, 'global', 'detail');
        $this->assertTrue($warmed->isHit());

        // Target helper smoke check.
        $this->assertSame(
            'person:1:global:detail',
            (new ProjectionTarget('person', 1, 'global', 'detail'))->key()
        );
    }

    public function test_read_model_migration_supports_clean_rollback_and_forward(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 1,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]));
    }
}
