<?php

declare(strict_types=1);

namespace Tests\Integration\Topics;

use App\Services\ReadModel\ProjectionWorker;
use App\Services\ReadModel\ReadModelStore;
use Database\Seeders\DisciplineSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class ExtendedTopicsAndNotesTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('cache')->flushdb();
        Redis::connection('state')->flushdb();
    }

    public function test_extended_topics_evidence_disciplines_glossary_bounded_posting_and_scholarly_notes(): void
    {
        $conn = DB::connection('pgsql_direct');
        DisciplineSeeder::seedOnConnection('pgsql_direct');
        $this->assertGreaterThanOrEqual(8, $conn->table('disciplines')->count());

        $surahId = (int) $conn->table('quran_surahs')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'number' => 1,
            'canonical_verse_count' => 1,
        ]);
        $verseId = (int) $conn->table('quran_verses')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'surah_id' => $surahId,
            'verse_number' => 1,
        ]);
        $hadithId = (int) $conn->table('hadiths')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'global_number' => 'EHD-TOPIC-1',
            'state' => 'published',
            'completeness' => 'complete',
        ]);

        // 1. Attach 20 topics to a single verse (§12 / TASK-0308) + 2 independent evidences on pair 1.
        $topicIds = [];
        for ($i = 1; $i <= 20; $i++) {
            $tid = (int) $conn->table('topics')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'code' => 't-ext-'.$i,
                'state' => 'active',
            ]);
            $topicIds[] = $tid;
            $conn->table('verse_topics')->insert([
                'verse_id' => $verseId,
                'topic_id' => $tid,
                'review_state' => 'verified',
            ]);
        }
        $this->assertSame(20, $conn->table('verse_topics')->where('verse_id', $verseId)->count());

        // Surah topics remain separate (never auto-copied from verse_topics).
        $this->assertSame(0, $conn->table('surah_topics')->where('surah_id', $surahId)->count());

        $conn->table('topic_assignment_evidence')->insert([
            ['verse_id' => $verseId, 'topic_id' => $topicIds[0], 'origin' => 'editorial', 'review_state' => 'verified'],
            ['verse_id' => $verseId, 'topic_id' => $topicIds[0], 'origin' => 'scholarly_citation', 'review_state' => 'verified'],
        ]);
        $this->assertSame(2, $conn->table('topic_assignment_evidence')->where('verse_id', $verseId)->where('topic_id', $topicIds[0])->count());

        // Negative: multiple targets on topic_assignment_evidence rejected by CHECK num_nonnulls=1.
        $multiTargetRejected = false;
        try {
            $conn->table('topic_assignment_evidence')->insert([
                'hadith_id' => $hadithId,
                'verse_id' => $verseId,
                'topic_id' => $topicIds[0],
                'origin' => 'editorial',
                'review_state' => 'verified',
            ]);
        } catch (QueryException) {
            $multiTargetRejected = true;
        }
        $this->assertTrue($multiTargetRejected);

        // Link hadith to topic 1 as well -> SharedTopicCandidateBuilder warms Redis WITHOUT creating N^2 DB relation rows!
        $conn->table('hadith_topics')->insert([
            'hadith_id' => $hadithId,
            'topic_id' => $topicIds[0],
            'review_state' => 'verified',
        ]);

        // 2. Scholarly notes (TASK-0309): minimal record (author_id=NULL, citation_id=NULL) succeeds; 0 or 2 targets rejected.
        $noteId = (int) $conn->table('scholarly_notes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'hadith_id' => $hadithId,
            'kind' => 'lexical',
            'original_text' => 'شرح غريب الحديث',
            'author_id' => null,
            'citation_id' => null,
            'review_state' => 'draft',
        ]);
        $this->assertGreaterThan(0, $noteId);

        $badNoteRejected = false;
        try {
            $conn->table('scholarly_notes')->insert([
                'public_id' => (string) Str::uuid(),
                'hadith_id' => null,
                'narration_id' => null,
                'chain_id' => null,
                'hadith_text_id' => null,
                'kind' => 'lexical',
                'original_text' => 'invalid',
                'review_state' => 'draft',
            ]);
        } catch (QueryException) {
            $badNoteRejected = true;
        }
        $this->assertTrue($badNoteRejected);

        // 3. No-reader auto-warm -> Redis HIT for topic posting list (0 rows added to hadith_verse_relations!).
        $worker = $this->app->make(ProjectionWorker::class);
        for ($i = 0; $i < 25; $i++) {
            if ($worker->runOnce(100) === 0) {
                break;
            }
        }

        $this->assertSame(0, $conn->table('hadith_verse_relations')->count());

        $store = $this->app->make(ReadModelStore::class);
        $posting = $store->atomicReadFull('topic', $topicIds[0], 'global', 'posting');
        $this->assertSame('HIT', $posting->status);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $posting->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('shared_topic_suggestion', $body['candidate_label']);
        $this->assertContains($verseId, $body['verse_ids']);
        $this->assertContains($hadithId, $body['hadith_ids']);
    }
}
