<?php

declare(strict_types=1);

namespace Tests\Integration\Schema;

use App\Models\AttributionRecord;
use App\Models\DataSource;
use App\Models\ImportIssue;
use App\Models\ImportMapping;
use App\Models\ImportRun;
use App\Models\License;
use App\Models\Locale;
use App\Models\RawRecord;
use App\Models\SourceVersion;
use App\Support\LocaleCode;
use Database\Seeders\LicenseSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class CoreSourceSchemaTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_all_nine_tables_use_generated_always_identity_and_exist(): void
    {
        $expectedTables = [
            'locales',
            'licenses',
            'data_sources',
            'source_versions',
            'import_runs',
            'raw_records',
            'import_mappings',
            'import_issues',
            'attribution_records',
        ];

        $rows = DB::connection('pgsql_direct')->select(
            "SELECT table_name, is_identity, identity_generation
             FROM information_schema.columns
             WHERE table_schema = 'public' AND column_name = 'id'"
        );

        $map = [];
        foreach ($rows as $row) {
            if (is_object($row) && isset($row->table_name)) {
                $map[(string) $row->table_name] = [
                    'is_identity' => (string) ($row->is_identity ?? ''),
                    'generation' => (string) ($row->identity_generation ?? ''),
                ];
            }
        }

        foreach ($expectedTables as $table) {
            $this->assertArrayHasKey($table, $map, "Expected table {$table} to exist.");
            $this->assertSame('YES', $map[$table]['is_identity'], "{$table}.id must be an IDENTITY column.");
            $this->assertSame('ALWAYS', $map[$table]['generation'], "{$table}.id must be GENERATED ALWAYS AS IDENTITY.");
        }
    }

    public function test_can_insert_100_locales_without_ddl_and_validates_bcp47(): void
    {
        $this->assertSame('tr-TR', LocaleCode::normalize('TR_tr'));
        $this->assertTrue(LocaleCode::isValid('uz-Cyrl-UZ'));
        $this->assertFalse(LocaleCode::isValid('invalid locale!'));

        $now = now();
        $rows = [];
        for ($i = 1; $i <= 100; $i++) {
            $code = sprintf('qaa-%03d', $i);
            $rows[] = [
                'code' => LocaleCode::normalize($code),
                'name' => "Synthetic Locale {$i}",
                'native_name' => "Yerel {$i}",
                'direction' => $i % 2 === 0 ? 'rtl' : 'ltr',
                'enabled' => $i <= 10,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        Locale::query()->insert($rows);
        $this->assertSame(100, Locale::query()->count());

        $this->expectException(InvalidArgumentException::class);
        Locale::query()->create([
            'code' => 'bad code!',
            'name' => 'Bad',
            'direction' => 'ltr',
        ]);
    }

    public function test_allows_missing_license_and_enforces_constraints_and_on_delete_restrict(): void
    {
        $pendingSource = DataSource::query()->create([
            'key' => 'unreviewed-source',
            'name' => 'Unreviewed Source',
            'license_id' => null,
            'trust_status' => 'pending_review',
        ]);
        $this->assertNull($pendingSource->license_id);
        $this->assertSame('pending_review', $pendingSource->trust_status);

        $license = License::query()->create([
            'code' => 'CC-BY-4.0',
            'name' => 'CC BY 4.0',
            'attribution_required' => true,
        ]);

        $approvedSource = DataSource::query()->create([
            'key' => 'hadith-kg',
            'name' => 'Hadith-KG',
            'license_id' => $license->id,
            'trust_status' => 'approved',
        ]);

        $sha = str_repeat('a', 64);
        $version = SourceVersion::query()->create([
            'source_id' => $approvedSource->id,
            'external_version' => 'v1.0.0',
            'sha256' => $sha,
            'retrieved_at' => now(),
            'raw_uri' => 'shared://imports/hadith-kg/hadith-kg.db',
        ]);

        // Duplicate (source_id, sha256) must fail.
        try {
            SourceVersion::query()->create([
                'source_id' => $approvedSource->id,
                'external_version' => 'v1.0.1',
                'sha256' => $sha,
                'retrieved_at' => now(),
                'raw_uri' => 'shared://imports/hadith-kg/dup.db',
            ]);
            $this->fail('Duplicate (source_id, sha256) must violate unique constraint.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23505', (string) $e->getCode());
        }

        // raw_records with both raw_json and raw_uri NULL must fail CHECK constraint.
        try {
            RawRecord::query()->create([
                'source_version_id' => $version->id,
                'source_table' => 'hadiths',
                'source_key' => 'h-1',
                'raw_json' => null,
                'raw_uri' => null,
                'content_hash' => str_repeat('b', 64),
            ]);
            $this->fail('raw_records with NULL raw_json and raw_uri must violate CHECK.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', (string) $e->getCode());
        }

        // locales invalid direction must fail CHECK constraint.
        try {
            Locale::query()->create([
                'code' => 'tr',
                'name' => 'Turkish',
                'direction' => 'xyz',
            ]);
            $this->fail('Invalid locale direction must violate CHECK.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23514', (string) $e->getCode());
        }

        $raw = RawRecord::query()->create([
            'source_version_id' => $version->id,
            'source_table' => 'hadiths',
            'source_key' => 'h-1',
            'raw_json' => ['id' => 1, 'text' => 'example'],
            'raw_uri' => null,
            'content_hash' => str_repeat('c', 64),
        ]);

        $run = ImportRun::query()->create([
            'source_version_id' => $version->id,
            'state' => 'completed_with_issues',
            'counters_json' => ['imported' => 1],
        ]);

        ImportIssue::query()->create([
            'run_id' => $run->id,
            'raw_record_id' => $raw->id,
            'code' => 'missing_optional',
            'severity' => 'info',
            'details_json' => ['field' => 'grading'],
            'state' => 'open',
        ]);

        AttributionRecord::query()->create([
            'data_source_id' => $approvedSource->id,
            'source_version_id' => $version->id,
            'license_id' => $license->id,
            'target_type' => 'hadith',
            'target_id' => 101,
            'attribution_text' => 'Hadith-KG CC BY 4.0',
            'rights_state' => 'verified',
        ]);

        // Deleting a referenced license must fail due to ON DELETE RESTRICT.
        try {
            DB::connection('pgsql_direct')->delete('DELETE FROM licenses WHERE id = ?', [$license->id]);
            $this->fail('Deleting referenced license must violate ON DELETE RESTRICT.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('23503', (string) $e->getCode());
        }
    }

    public function test_bulk_1000_import_mappings_and_lookup_uses_index_scan(): void
    {
        $source = DataSource::query()->create([
            'key' => 'hadith-kg-perf',
            'name' => 'Hadith-KG',
            'trust_status' => 'approved',
        ]);

        $now = now();
        $batch = [];
        for ($i = 1; $i <= 1000; $i++) {
            $batch[] = [
                'source_id' => $source->id,
                'source_table' => 'hadiths',
                'external_id' => "ext-{$i}",
                'target_type' => 'hadith',
                'target_id' => 10000 + $i,
                'raw_record_id' => null,
                'identity_state' => 'verified',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        ImportMapping::query()->insert($batch);
        $this->assertSame(1000, ImportMapping::query()->count());

        $direct = DB::connection('pgsql_direct');
        $direct->statement('ANALYZE import_mappings');
        $direct->beginTransaction();
        $direct->statement('SET LOCAL enable_seqscan = off');
        $planRows = $direct->select(
            'EXPLAIN (ANALYZE, FORMAT TEXT) SELECT * FROM import_mappings WHERE source_id = ? AND source_table = ? AND external_id = ? AND target_type = ?',
            [$source->id, 'hadiths', 'ext-500', 'hadith']
        );
        $direct->commit();

        $planText = implode("\n", array_map(static fn (object $r): string => (string) ($r->{'QUERY PLAN'} ?? ''), $planRows));
        $this->assertStringContainsString('Index', $planText);
    }

    public function test_seeders_are_idempotent_and_migrations_support_rollback_and_forward(): void
    {
        (new LocaleSeeder)->run();
        $firstLocaleCount = Locale::query()->count();
        (new LocaleSeeder)->run();
        $this->assertSame($firstLocaleCount, Locale::query()->count());
        $this->assertGreaterThanOrEqual(3, $firstLocaleCount);

        (new LicenseSeeder)->run();
        $firstLicenseCount = License::query()->count();
        (new LicenseSeeder)->run();
        $this->assertSame($firstLicenseCount, License::query()->count());
        $this->assertGreaterThanOrEqual(3, $firstLicenseCount);

        $exitRollback = Artisan::call('migrate:rollback', [
            '--database' => 'pgsql_direct',
            '--step' => 2,
            '--force' => true,
        ]);
        $this->assertSame(0, $exitRollback);

        $exitMigrate = Artisan::call('migrate', [
            '--database' => 'pgsql_direct',
            '--force' => true,
        ]);
        $this->assertSame(0, $exitMigrate);
    }
}
