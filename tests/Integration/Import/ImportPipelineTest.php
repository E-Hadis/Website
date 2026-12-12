<?php

declare(strict_types=1);

namespace Tests\Integration\Import;

use App\Models\ImportIssue;
use App\Models\ImportMapping;
use App\Models\ImportRun;
use App\Models\OutboxEvent;
use App\Models\Person;
use App\Models\SourceVersion;
use App\Services\Import\ArabicOffsetValidator;
use App\Services\Import\Contracts\ImportStepMapper;
use App\Services\Import\EnrichmentPolicy;
use App\Services\Import\ImportPipeline;
use App\Services\Import\QuarantineService;
use App\Services\Import\SourceRegistryService;
use App\Services\Import\StepContext;
use App\Services\Import\StepResult;
use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelPayload;
use App\Services\ReadModel\ReadModelStore;
use App\Support\NameNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SQLite3;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class ImportPipelineTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/ehadis-pipeline-'.bin2hex(random_bytes(4));
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (scandir($this->tempDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                @unlink($this->tempDir.'/'.$entry);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_copy_staging_emits_zero_outbox_canonical_merge_emits_outbox_and_worker_warms_redis(): void
    {
        $dbPath = $this->createSyntheticRawisSqlite(500);
        $sourceVersion = $this->registerSourceVersion($dbPath, 'copy-v1');

        $pipeline = app(ImportPipeline::class);
        $pipeline->registerMapper($this->makePersonTestMapper());

        $outboxBeforeStaging = OutboxEvent::query()->count();
        $outboxCountDuringStaging = null;

        $report = $pipeline->execute($sourceVersion, $dbPath, [
            'step' => 'persons',
            'chunk_size' => 500,
            'on_after_staging' => function () use (&$outboxCountDuringStaging): void {
                $outboxCountDuringStaging = OutboxEvent::query()->count();
            },
        ]);

        // Staging COPY must produce ZERO new canonical outbox events.
        $this->assertSame($outboxBeforeStaging, $outboxCountDuringStaging);
        $this->assertSame('completed', $report['state']);
        $this->assertSame(500, $report['steps']['persons']['inserted']);
        $this->assertSame(500, Person::query()->count());

        // Canonical merge MUST have produced new outbox events via DB triggers.
        $this->assertGreaterThan($outboxBeforeStaging, OutboxEvent::query()->count());

        // No-reader auto-warm: ProjectionWorker populates Redis without any HTTP GET request.
        $worker = app(ProjectionWorker::class);
        $worker->runOnce(100);

        $firstPerson = Person::query()->orderBy('id')->firstOrFail();
        $store = app(ReadModelStore::class);
        $read = $store->atomicReadFull('person', $firstPerson->id, 'global', 'detail');

        $this->assertSame(ReadModelPayload::STATUS_HIT, $read->status);
    }

    public function test_crash_mid_chunk_rolls_back_and_resume_finishes_without_duplicates(): void
    {
        $dbPath = $this->createSyntheticRawisSqlite(10);
        $sourceVersion = $this->registerSourceVersion($dbPath, 'resume-v1');

        $failOnChunk2 = true;
        $pipeline = app(ImportPipeline::class);
        $pipeline->registerMapper($this->makePersonTestMapper(failOnChunkNo: 2, failFlag: $failOnChunk2));

        try {
            $pipeline->execute($sourceVersion, $dbPath, ['step' => 'persons', 'chunk_size' => 4]);
            $this->fail('Expected controlled crash on chunk 2.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated crash on chunk 2', $e->getMessage());
        }

        // Chunk 1 (4 rows) committed; chunk 2 rolled back atomically.
        $this->assertSame(4, Person::query()->count());
        $failedRun = ImportRun::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('failed', $failedRun->state);

        // Resume with failure disabled: must skip chunk 1 and complete rows 5..10 with 0 duplicates.
        $failOnChunk2 = false;
        $resumeReport = $pipeline->execute($sourceVersion, $dbPath, [
            'step' => 'persons',
            'chunk_size' => 4,
            'resume' => true,
        ]);

        $this->assertSame($failedRun->id, $resumeReport['run_id']);
        $this->assertSame('completed', $resumeReport['state']);
        $this->assertSame(10, Person::query()->count());
        $this->assertSame(10, ImportMapping::query()->where('source_table', 'rawis')->count());
    }

    public function test_quarantine_isolates_invalid_and_rights_blocked_rows_while_valid_rows_continue(): void
    {
        $path = $this->tempDir.'/quarantine.sqlite';
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, is_stub INTEGER DEFAULT 0, rights_blocked INTEGER DEFAULT 0)');
            $db->exec("INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (1, 'محمد بن شهاب', 0, 0)");
            $db->exec("INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (2, '', 0, 0)"); // invalid_required
            $db->exec("INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (3, 'مقيد الحقوق', 0, 1)"); // rights_blocked
            $db->exec("INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (4, 'راوٍ مجهول', 1, 0)"); // unresolved_identity + missing_optional
        } finally {
            $db->close();
        }

        $sourceVersion = $this->registerSourceVersion($path, 'quarantine-v1');
        $pipeline = app(ImportPipeline::class);
        $pipeline->registerMapper($this->makePersonTestMapper());

        $report = $pipeline->execute($sourceVersion, $path, ['step' => 'persons', 'chunk_size' => 10]);

        $this->assertSame('completed_with_issues', $report['state']);
        $this->assertSame(2, $report['steps']['persons']['inserted']);
        $this->assertSame(2, $report['steps']['persons']['quarantined']);
        $this->assertSame(1, $report['steps']['persons']['invalid_required']);
        $this->assertSame(1, $report['steps']['persons']['rights_blocked']);
        $this->assertSame(1, $report['steps']['persons']['unresolved_identity']);
        $this->assertSame(1, $report['steps']['persons']['missing_optional']);
        $this->assertSame(2, Person::query()->count());
        $this->assertSame(2, ImportIssue::query()->where('run_id', $report['run_id'])->count());

        // Audit command reports reconciliation & quarantine summary cleanly.
        $this->artisan('ehadis:import:audit', ['--run-id' => (string) $report['run_id'], '--json' => true])
            ->assertExitCode(0);
    }

    public function test_idempotent_enrichment_never_overwrites_with_null_and_unchanged_reimport_emits_zero_outbox(): void
    {
        $path1 = $this->tempDir.'/enrich_1.sqlite';
        $db = new SQLite3($path1, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        try {
            $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, is_stub INTEGER DEFAULT 0, rights_blocked INTEGER DEFAULT 0)');
            $db->exec("INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (1, 'أبو هريرة', 0, 0)");
        } finally {
            $db->close();
        }

        $sv1 = $this->registerSourceVersion($path1, 'enrich-v1');
        $pipeline = app(ImportPipeline::class);
        $pipeline->registerMapper($this->makePersonTestMapper());

        $pipeline->execute($sv1, $path1, ['step' => 'persons', 'chunk_size' => 10]);
        $person = Person::query()->firstOrFail();
        $this->assertSame('أبو هريرة', $person->canonical_name_ar);

        // Re-run with identical source -> unchanged = 1, 0 new outbox events!
        $outboxBefore = OutboxEvent::query()->count();
        $reReport = $pipeline->execute($sv1, $path1, ['step' => 'persons', 'chunk_size' => 10]);
        $this->assertSame(1, $reReport['steps']['persons']['unchanged']);
        $this->assertSame(0, $reReport['steps']['persons']['updated']);
        $this->assertSame($outboxBefore, OutboxEvent::query()->count());

        // Re-import with NULL/empty canonical_name_ar via EnrichmentPolicy must preserve verified value.
        $merged = app(EnrichmentPolicy::class)->mergeNonNull(
            ['canonical_name_ar' => 'أبو هريرة', 'birth_year_summary' => null],
            ['canonical_name_ar' => null, 'birth_year_summary' => '21 BH'],
        );
        $this->assertTrue($merged['changed']);
        $this->assertSame('أبو هريرة', $merged['merged']['canonical_name_ar']);
        $this->assertSame('21 BH', $merged['merged']['birth_year_summary']);
    }

    public function test_arabic_offset_validator_accepts_codepoints_and_rejects_broken_utf8_bytes(): void
    {
        $validator = app(ArabicOffsetValidator::class);
        $prefix = 'حَدَّثَنَا الحُمَيْدِيُّ قَالَ: ';
        $matn = 'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ';
        $full = $prefix.$matn;

        $cpStart = mb_strlen($prefix, 'UTF-8');
        $cpEnd = mb_strlen($full, 'UTF-8');

        $ok = $validator->validateAndSlice($full, $cpStart, $cpEnd, ArabicOffsetValidator::UNIT_CODEPOINTS);
        $this->assertTrue($ok['valid']);
        $this->assertSame($matn, $ok['slice']);

        // Misaligned byte offset splits a 2-byte Arabic UTF-8 sequence.
        $bad = $validator->validateAndSlice($full, 1, 10, ArabicOffsetValidator::UNIT_UTF8_BYTES);
        $this->assertFalse($bad['valid']);
        $this->assertNotNull($bad['reason']);
    }

    private function createSyntheticRawisSqlite(int $count): string
    {
        $path = $this->tempDir."/rawis_{$count}.sqlite";
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);

        try {
            $db->exec('CREATE TABLE rawis (id INTEGER PRIMARY KEY, name TEXT, is_stub INTEGER DEFAULT 0, rights_blocked INTEGER DEFAULT 0)');
            $db->exec('BEGIN');
            $stmt = $db->prepare('INSERT INTO rawis (id, name, is_stub, rights_blocked) VALUES (:id, :name, 0, 0)');
            assert($stmt !== false);
            for ($i = 1; $i <= $count; $i++) {
                $stmt->bindValue(':id', $i, SQLITE3_INTEGER);
                $stmt->bindValue(':name', "الراوي رقم {$i}", SQLITE3_TEXT);
                $stmt->execute();
                $stmt->reset();
            }
            $db->exec('COMMIT');
        } finally {
            $db->close();
        }

        return $path;
    }

    private function registerSourceVersion(string $path, string $version): SourceVersion
    {
        $reg = app(SourceRegistryService::class)->register(
            sourceKey: 'hadith-kg',
            externalVersion: $version,
            sha256: (string) hash_file('sha256', $path),
            rawUri: $path,
            manifest: ['offset_convention' => ['detected' => ArabicOffsetValidator::UNIT_CODEPOINTS]],
        );

        return $reg['source_version'];
    }

    private function makePersonTestMapper(?int $failOnChunkNo = null, bool &$failFlag = false): ImportStepMapper
    {
        return new class($failOnChunkNo, $failFlag) implements ImportStepMapper
        {
            private bool $shouldFail;

            public function __construct(
                private readonly ?int $failOnChunkNo,
                bool &$failFlag,
            ) {
                $this->shouldFail = &$failFlag;
            }

            public function stepCode(): string
            {
                return 'persons';
            }

            public function sourceTable(): string
            {
                return 'rawis';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function fetchChunk(SQLite3 $db, ?string $afterSourceKey, int $limit): array
            {
                $afterId = $afterSourceKey !== null ? (int) $afterSourceKey : 0;
                $stmt = $db->prepare('SELECT id, name, is_stub, rights_blocked FROM rawis WHERE id > :after ORDER BY id ASC LIMIT :limit');
                if ($stmt === false) {
                    return [];
                }
                $stmt->bindValue(':after', $afterId, SQLITE3_INTEGER);
                $stmt->bindValue(':limit', $limit, SQLITE3_INTEGER);
                $res = $stmt->execute();
                if ($res === false) {
                    return [];
                }

                $rows = [];
                while (($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $rows[] = [
                        'source_key' => (string) $r['id'],
                        'payload' => [
                            'id' => (int) $r['id'],
                            'name' => $r['name'],
                            'is_stub' => (int) $r['is_stub'],
                            'rights_blocked' => (int) $r['rights_blocked'],
                        ],
                    ];
                }

                return $rows;
            }

            public function processChunk(StepContext $context, array $rows): StepResult
            {
                if ($this->failOnChunkNo !== null && $context->chunkNo === $this->failOnChunkNo && $this->shouldFail) {
                    throw new RuntimeException("Simulated crash on chunk {$context->chunkNo}");
                }

                $result = new StepResult;
                $externalIds = array_column($rows, 'source_key');

                /** @var array<string, int> $existingMap */
                $existingMap = ImportMapping::query()
                    ->where('source_id', $context->sourceId)
                    ->where('source_table', 'rawis')
                    ->where('target_type', 'person')
                    ->whereIn('external_id', $externalIds)
                    ->pluck('target_id', 'external_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                foreach ($rows as $row) {
                    $payload = $row['payload'];
                    $name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
                    $rightsBlocked = ((int) ($payload['rights_blocked'] ?? 0)) === 1;
                    $isStub = ((int) ($payload['is_stub'] ?? 0)) === 1;

                    if ($rightsBlocked) {
                        $result->addQuarantine($row['raw_record_id'], QuarantineService::CATEGORY_RIGHTS_BLOCKED, 'rights_restricted', ['source_key' => $row['source_key']]);

                        continue;
                    }

                    if ($name === '') {
                        $result->addQuarantine($row['raw_record_id'], QuarantineService::CATEGORY_INVALID_REQUIRED, 'missing_name', ['source_key' => $row['source_key']]);

                        continue;
                    }

                    if ($isStub) {
                        $result->unresolvedIdentity++;
                        $result->missingOptional++;
                    }

                    if (isset($existingMap[$row['source_key']])) {
                        if (! $row['raw_changed']) {
                            $result->unchanged++;

                            continue;
                        }

                        $person = Person::query()->find($existingMap[$row['source_key']]);
                        if ($person instanceof Person) {
                            $merge = $context->enrichment->mergeNonNull(
                                ['canonical_name_ar' => $person->canonical_name_ar],
                                ['canonical_name_ar' => $name],
                            );
                            if ($merge['changed']) {
                                $person->forceFill($merge['merged'])->save();
                                $result->updated++;
                            } else {
                                $result->unchanged++;
                            }
                        }

                        continue;
                    }

                    $personId = (int) DB::connection('pgsql_direct')->table('persons')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        'canonical_name_ar' => $name,
                        'display_name_fallback' => $name,
                        'is_stub' => $isStub,
                        'identity_state' => $isStub ? 'stub' : 'verified',
                        'raw_record_id' => $row['raw_record_id'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::connection('pgsql_direct')->table('person_names')->insert([
                        'person_id' => $personId,
                        'locale_id' => null,
                        'name' => $name,
                        'normalized_name' => NameNormalizer::normalize($name),
                        'name_type' => 'primary',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::connection('pgsql_direct')->table('import_mappings')->insert([
                        'source_id' => $context->sourceId,
                        'source_table' => 'rawis',
                        'external_id' => $row['source_key'],
                        'target_type' => 'person',
                        'target_id' => $personId,
                        'raw_record_id' => $row['raw_record_id'],
                        'identity_state' => $isStub ? 'candidate' : 'verified',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $result->inserted++;
                }

                return $result;
            }
        };
    }
}
