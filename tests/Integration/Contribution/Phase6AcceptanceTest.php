<?php

declare(strict_types=1);

namespace Tests\Integration\Contribution;

use App\Models\User;
use App\Services\Contribution\ProposalService;
use App\Services\Contribution\PublishTranslationProposal;
use App\Services\Contribution\TranslationAiAdapter;
use App\Services\Import\Quran\QuranCoreImporter;
use App\Services\Translation\TranslationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

final class Phase6AcceptanceTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    public function test_20_plus_ai_rules_race_idempotency_high_risk_scholar_and_revoke_rollback(): void
    {
        $conn = DB::connection('pgsql_direct');

        $verseTextId = $this->seedFatihaVerseText();
        $trId = (int) $conn->table('locales')->insertGetId([
            'code' => 'tr', 'name' => 'Turkish', 'direction' => 'ltr', 'enabled' => true,
        ]);
        $licId = (int) ($conn->table('licenses')->orderBy('id')->value('id') ?? 0);
        if ($licId === 0) {
            $licId = (int) $conn->table('licenses')->insertGetId([
                'code' => 'cc-by-4', 'name' => 'CC BY 4.0',
            ]);
        }
        $editionId = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(), 'locale_id' => $trId, 'code' => 'community-tr', 'kind' => 'community', 'title' => 'Topluluk Meali', 'license_id' => $licId, 'state' => 'published',
        ]);

        /** @var TranslationService $translationService */
        $translationService = app(TranslationService::class);
        $initial = $translationService->publishImported([
            'verse_text_id' => $verseTextId,
            'edition_id' => $editionId,
            'locale_id' => $trId,
            'text' => 'Rahman ve Rahim Allah adıyla (v1)',
            'source_text_hash' => hash('sha256', 'بِسْمِ اللَّهِ'),
            'license_id' => $licId,
        ]);
        $targetId = $initial['target_id'];
        $initialRevId = $initial['revision_id'];

        // Create author + 21 distinct voters + 1 scholar
        $author = User::factory()->create();
        $voters = User::factory()->count(21)->create();
        $scholar = User::factory()->create();

        /** @var ProposalService $proposals */
        $proposals = app(ProposalService::class);
        /** @var PublishTranslationProposal $publisher */
        $publisher = app(PublishTranslationProposal::class);

        // 1. Submit proposal
        $submitted = $proposals->submit($targetId, (int) $author->id, 'Rahmân ve Rahîm olan Allah\'ın adıyla', 'standard', 1);
        $proposalId = $submitted['id'];

        // 2. Self-vote forbidden
        try {
            $proposals->vote($proposalId, (int) $author->id, 'approve');
            $this->fail('Expected self-vote to throw InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // 3. Cast 19 votes + duplicate vote from voter[0] (must NOT count twice!)
        for ($i = 0; $i < 19; $i++) {
            $r = $proposals->vote($proposalId, (int) $voters[$i]->id, 'approve');
            $this->assertTrue($r['counted']);
        }
        $dup = $proposals->vote($proposalId, (int) $voters[0]->id, 'approve');
        $this->assertFalse($dup['counted']);
        $this->assertSame(19, $dup['approve_count']);

        // 4. Record AI pass, but 19+AI MUST be rejected
        $proposals->recordAiReview($proposalId, $submitted['candidate_hash'], 'gemini', 'gemini-2.5-flash', 'pass', 0.98);
        $res19 = $publisher->execute($proposalId);
        $this->assertFalse($res19['published']);
        $this->assertStringContainsString('insufficient_human_votes:19/20', $res19['reason']);

        // 5. Text edit changes candidate_hash and resets votes + AI verdict
        $newHash = $proposals->updateText($proposalId, (int) $author->id, 'Rahmân ve Rahîm olan Allah\'ın adıyla (düzeltilmiş)');
        $this->assertNotSame($submitted['candidate_hash'], $newHash);
        $afterEdit = $conn->table('translation_proposals')->where('id', $proposalId)->first();
        $this->assertSame(0, (int) $afterEdit->human_approve_count);
        $this->assertNull($afterEdit->ai_verdict);

        // 6. Cast 20 votes on new hash + AI fail/timeout -> MUST be rejected!
        for ($i = 0; $i < 20; $i++) {
            $proposals->vote($proposalId, (int) $voters[$i]->id, 'approve');
        }
        $proposals->recordAiReview($proposalId, $newHash, 'gemini', 'gemini-2.5-flash', 'fail', 0.25);
        $resFail = $publisher->execute($proposalId);
        $this->assertFalse($resFail['published']);
        $this->assertSame('ai_review_not_passed:fail', $resFail['reason']);

        // 7. AI pass + 20 votes -> PUBLISHED! Second concurrent call is idempotent (exactly-once!)
        $proposals->recordAiReview($proposalId, $newHash, 'gemini', 'gemini-2.5-flash', 'pass', 0.99);
        $pub1 = $publisher->execute($proposalId);
        $this->assertTrue($pub1['published']);
        $this->assertSame('published', $pub1['status']);
        $this->assertNotNull($pub1['revision_id']);

        $pub2 = $publisher->execute($proposalId);
        $this->assertTrue($pub2['published']);
        $this->assertSame('already_published', $pub2['reason']);
        $this->assertSame($pub1['revision_id'], $pub2['revision_id']);

        // 8. Stale base_publication_version -> 409 Conflict
        try {
            $proposals->submit($targetId, (int) $author->id, 'Stale proposal', 'standard', 1);
            $this->fail('Expected stale base_publication_version 409.');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }

        // 9. Revoke & rollback restores initialRevId!
        $revoked = $publisher->revoke($proposalId, (int) $scholar->id, 'Editorial correction');
        $this->assertTrue($revoked);
        $curRev = (int) $conn->table('translation_publications')->where('target_id', $targetId)->value('current_revision_id');
        $this->assertSame($initialRevId, $curRev);

        // 10. High-risk proposal requires scholar_reviewer_id even after 20+AI pass
        $curVer = $proposals->currentPublicationVersion($targetId);
        $hr = $proposals->submit($targetId, (int) $author->id, 'Yüksek riskli meal önerisi', 'high_risk', $curVer);
        for ($i = 0; $i < 20; $i++) {
            $proposals->vote($hr['id'], (int) $voters[$i]->id, 'approve');
        }
        $proposals->recordAiReview($hr['id'], $hr['candidate_hash'], 'gemini', 'gemini-2.5-flash', 'pass', 0.97);

        $hrWait = $publisher->execute($hr['id']);
        $this->assertFalse($hrWait['published']);
        $this->assertSame('awaiting_scholar', $hrWait['status']);

        $hrApproved = $publisher->execute($hr['id'], (int) $scholar->id);
        $this->assertTrue($hrApproved['published']);
        $this->assertSame('published', $hrApproved['status']);

        // 11. Independent AI prompt NEVER leaks vote counts
        $aiAdapter = new TranslationAiAdapter;
        $prompt = $aiAdapter->buildIndependentReviewPrompt('بِسْمِ اللَّهِ', 'ar', 'In the name of Allah', 'en');
        $this->assertStringNotContainsString('vote', strtolower($prompt['user']));

        // 12. Private SSE requires auth and returns private, no-store
        $this->get("/tr/katki/teklif/{$proposalId}/stream")->assertStatus(401);
        $sseRes = $this->actingAs($author)->get("/tr/katki/teklif/{$proposalId}/stream");
        $sseRes->assertStatus(200);
        $this->assertStringContainsString('text/event-stream', (string) $sseRes->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $sseRes->headers->get('Cache-Control'));
    }

    public function test_multilingual_comparison_order_etag_8_source_limit_and_zero_sql_warm_read(): void
    {
        $conn = DB::connection('pgsql_direct');

        $verseTextId = $this->seedFatihaVerseText();
        $trId = (int) $conn->table('locales')->insertGetId([
            'code' => 'tr', 'name' => 'Turkish', 'direction' => 'ltr', 'enabled' => true,
        ]);
        $enId = (int) $conn->table('locales')->insertGetId([
            'code' => 'en', 'name' => 'English', 'direction' => 'ltr', 'enabled' => true,
        ]);
        $licId = (int) ($conn->table('licenses')->orderBy('id')->value('id') ?? 0);
        if ($licId === 0) {
            $licId = (int) $conn->table('licenses')->insertGetId([
                'code' => 'cc-by-4', 'name' => 'CC BY 4.0',
            ]);
        }
        $ed1 = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(), 'locale_id' => $trId, 'code' => 'tr-meal-1', 'kind' => 'import', 'title' => 'TR Meal 1', 'license_id' => $licId, 'state' => 'published',
        ]);
        $ed2 = (int) $conn->table('translation_editions')->insertGetId([
            'public_id' => (string) Str::uuid(), 'locale_id' => $enId, 'code' => 'en-meal-1', 'kind' => 'import', 'title' => 'EN Meal 1', 'license_id' => $licId, 'state' => 'published',
        ]);

        /** @var TranslationService $ts */
        $ts = app(TranslationService::class);
        $ts->publishImported([
            'verse_text_id' => $verseTextId, 'edition_id' => $ed1, 'locale_id' => $trId,
            'text' => 'Türkçe Meal Metni', 'source_text_hash' => hash('sha256', 'بِسْمِ اللَّهِ'), 'license_id' => $licId,
        ]);
        $ts->publishImported([
            'verse_text_id' => $verseTextId, 'edition_id' => $ed2, 'locale_id' => $enId,
            'text' => 'English Translation Text', 'source_text_hash' => hash('sha256', 'بِسْمِ اللَّهِ'), 'license_id' => $licId,
        ]);

        // 1. >8 sources rejected with 422
        $this->get('/tr/mealler/karsilastir/1/1/1,2,3,4,5,6,7,8,9')->assertStatus(422);

        // 2. Order-preserving ETag: [ed1, ed2] !== [ed2, ed1]
        $resA = $this->get("/tr/mealler/karsilastir/1/1/{$ed1},{$ed2}");
        $resA->assertStatus(200);
        $resA->assertHeader('X-Robots-Tag', 'noindex, follow');
        $etagA = (string) $resA->headers->get('ETag');
        $this->assertSame([$ed1, $ed2], $resA->json('edition_order'));

        $resB = $this->get("/tr/mealler/karsilastir/1/1/{$ed2},{$ed1}");
        $resB->assertStatus(200);
        $etagB = (string) $resB->headers->get('ETag');
        $this->assertNotSame($etagA, $etagB);
        $this->assertSame([$ed2, $ed1], $resB->json('edition_order'));

        // 3. Warm Redis read -> 0 SQL + 304 support
        $sqlCount = 0;
        DB::listen(static function () use (&$sqlCount): void {
            $sqlCount++;
        });
        $warm = $this->get("/tr/mealler/karsilastir/1/1/{$ed1},{$ed2}");
        $warm->assertStatus(200);
        $this->assertTrue((bool) $warm->json('cache_hit'));
        $this->assertSame(0, $sqlCount);

        $this->withHeader('If-None-Match', $etagA)->get("/tr/mealler/karsilastir/1/1/{$ed1},{$ed2}")->assertStatus(304);
    }

    private function seedFatihaVerseText(): int
    {
        $path = sys_get_temp_dir().'/phase6-fatiha-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($path, json_encode([
            'surahs' => [
                [
                    'number' => 1,
                    'canonical_verse_count' => 1,
                    'revelation_type' => 'meccan',
                    'name_ar' => 'الفاتحة',
                    'verses' => [
                        ['number' => 1, 'exact_text' => 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ'],
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        try {
            $this->app->make(QuranCoreImporter::class)->importFromJsonFile($path);
        } finally {
            @unlink($path);
        }

        return (int) DB::connection('pgsql_direct')->table('quran_verse_texts')->orderBy('id')->value('id');
    }
}
