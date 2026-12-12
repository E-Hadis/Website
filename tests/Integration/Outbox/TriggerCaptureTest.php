<?php

declare(strict_types=1);

namespace Tests\Integration\Outbox;

use App\Models\DataSource;
use App\Models\Locale;
use App\Models\OutboxEvent;
use App\Models\OutboxSinkState;
use App\Models\RawRecord;
use App\Models\SourceVersion;
use App\Models\User;
use App\Models\Work;
use App\Models\WorkTitle;
use App\Services\AuditService;
use App\Services\Outbox\OutboxWakeUpDispatcher;
use App\Support\Outbox\OutboxTriggerInstaller;
use Database\Seeders\LicenseSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class TriggerCaptureTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_eloquent_upsert_raw_sql_and_seeders_produce_outbox_events_and_sink_states(): void
    {
        $locale = Locale::query()->create([
            'code' => 'tr',
            'name' => 'Turkish',
            'direction' => 'ltr',
            'enabled' => true,
        ]);

        $event = OutboxEvent::query()->where('event_type', 'canonical.locales.changed')->first();
        $this->assertNotNull($event);
        $this->assertSame('locale', $event->aggregate_type);
        $this->assertSame($locale->id, $event->aggregate_id);
        $this->assertSame('INSERT', $event->payload['op'] ?? null);
        $this->assertSame([$locale->id], $event->payload['entity_ids'] ?? null);

        $sinks = OutboxSinkState::query()
            ->where('outbox_event_id', $event->id)
            ->orderBy('sink_name')
            ->pluck('state', 'sink_name')
            ->all();

        $this->assertSame(['redis' => 'pending', 'snapshot' => 'pending'], $sinks);

        // Seeders running via canonical upsert must emit outbox events cleanly without Eloquent observers.
        (new LocaleSeeder)->run();
        (new LicenseSeeder)->run();

        $this->assertGreaterThan(0, OutboxEvent::query()->where('event_type', 'canonical.licenses.changed')->count());
    }

    public function test_bulk_1000_row_insert_produces_bounded_batches_not_1000_events(): void
    {
        $now = now();
        $rows = [];
        for ($i = 1; $i <= 1000; $i++) {
            $rows[] = [
                'public_id' => (string) Str::uuid(),
                'display_name_fallback' => "Ravî {$i}",
                'is_stub' => true,
                'identity_state' => 'stub',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::connection('pgsql')->table('persons')->insert($rows);

        $events = OutboxEvent::query()->where('event_type', 'canonical.persons.changed')->get();
        $this->assertLessThanOrEqual(2, $events->count());
        $this->assertSame(2, $events->count());

        $totalCapturedIds = array_sum(array_map(
            static fn (OutboxEvent $ev): int => count((array) ($ev->payload['entity_ids'] ?? [])),
            $events->all(),
        ));
        $this->assertSame(1000, $totalCapturedIds);
    }

    public function test_update_captures_old_and_new_fk_refs_and_delete_preserves_old_refs(): void
    {
        $w1 = Work::query()->create(['original_title' => 'Eser 1']);
        $w2 = Work::query()->create(['original_title' => 'Eser 2']);
        $title = WorkTitle::query()->create(['work_id' => $w1->id, 'title' => 'Başlık 1', 'title_type' => 'known']);

        DB::connection('pgsql')->update('UPDATE work_titles SET work_id = ? WHERE id = ?', [$w2->id, $title->id]);

        $updateEvent = OutboxEvent::query()
            ->where('event_type', 'canonical.work_titles.changed')
            ->where('payload->op', 'UPDATE')
            ->latest('id')
            ->first();

        $this->assertNotNull($updateEvent);
        $this->assertSame($w1->id, $updateEvent->payload['affected_old_refs'][0]['work_id'] ?? null);
        $this->assertSame($w2->id, $updateEvent->payload['affected_new_refs'][0]['work_id'] ?? null);

        DB::connection('pgsql')->delete('DELETE FROM work_titles WHERE id = ?', [$title->id]);

        $deleteEvent = OutboxEvent::query()
            ->where('event_type', 'canonical.work_titles.changed')
            ->where('payload->op', 'DELETE')
            ->latest('id')
            ->first();

        $this->assertNotNull($deleteEvent);
        $this->assertSame($w2->id, $deleteEvent->payload['affected_old_refs'][0]['work_id'] ?? null);
        $this->assertSame([], $deleteEvent->payload['affected_new_refs'] ?? null);
    }

    public function test_loop_prohibited_tables_never_emit_outbox_events_and_cannot_install_triggers(): void
    {
        $source = DataSource::query()->create(['key' => 'src', 'name' => 'Src', 'trust_status' => 'approved']);
        $version = SourceVersion::query()->create([
            'source_id' => $source->id,
            'external_version' => '1.0',
            'sha256' => str_repeat('a', 64),
            'retrieved_at' => now(),
        ]);

        $countBefore = OutboxEvent::query()->count();

        RawRecord::query()->create([
            'source_version_id' => $version->id,
            'source_table' => 'hadiths',
            'source_key' => 'h-1',
            'raw_json' => ['ok' => true],
            'content_hash' => str_repeat('b', 64),
        ]);

        User::factory()->create();

        app(AuditService::class)->record('system', null, 'loop.test', 'system');

        $this->assertSame($countBefore, OutboxEvent::query()->count());

        $caught = false;
        try {
            OutboxTriggerInstaller::install('raw_records', 'raw_record');
        } catch (InvalidArgumentException) {
            $caught = true;
        }
        $this->assertTrue($caught);
    }

    public function test_transaction_rollback_leaves_zero_outbox_events(): void
    {
        $beforeEvents = OutboxEvent::query()->count();
        $beforeSinks = OutboxSinkState::query()->count();

        $conn = DB::connection('pgsql');
        $conn->beginTransaction();
        $conn->table('locales')->insert([
            'code' => 'zz-001',
            'name' => 'Rolled Back',
            'direction' => 'ltr',
            'enabled' => true,
        ]);
        $conn->rollBack();

        $this->assertSame($beforeEvents, OutboxEvent::query()->count());
        $this->assertSame($beforeSinks, OutboxSinkState::query()->count());
    }

    public function test_wake_up_failure_never_breaks_committed_transaction_and_leaves_event_unprocessed(): void
    {
        $originalHost = config('database.redis.state.host');
        $originalPort = config('database.redis.state.port');
        $originalPersistent = config('database.redis.options.persistent');

        config([
            'database.redis.options.persistent' => false,
            'database.redis.state.host' => '127.0.0.1',
            'database.redis.state.port' => 63999,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstances();

        try {
            DB::connection('pgsql')->transaction(function (): void {
                Locale::query()->create([
                    'code' => 'de',
                    'name' => 'German',
                    'direction' => 'ltr',
                ]);
                app(OutboxWakeUpDispatcher::class)->dispatchAfterCommit('test_outage');
            });
        } finally {
            config([
                'database.redis.options.persistent' => $originalPersistent,
                'database.redis.state.host' => $originalHost,
                'database.redis.state.port' => $originalPort,
            ]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstances();
        }

        $ev = OutboxEvent::query()->where('event_type', 'canonical.locales.changed')->first();
        $this->assertNotNull($ev);
        $this->assertNull($ev->processed_at);
    }

    public function test_outbox_migrations_support_clean_rollback_and_forward(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 2,
            '--force' => true,
        ]));

        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]));
    }
}
