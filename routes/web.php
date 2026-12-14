<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\AdminMfaController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Contribution\ContributionController;
use App\Http\Controllers\DeliverySmokeController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Public\ComparisonController;
use App\Http\Controllers\Public\DocumentationController;
use App\Http\Controllers\Public\PublicEntityController;
use App\Http\Controllers\Public\PublicHadithController;
use App\Http\Controllers\Public\PublicPrayerController;
use App\Http\Controllers\Public\PublicQuranController;
use App\Http\Controllers\Public\PublicReaderController;
use App\Http\Controllers\Public\PublicSearchController;
use App\Http\Controllers\Public\SitemapController;
use App\Http\Controllers\User\UserPrivateController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$sessionlessMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

Route::withoutMiddleware($sessionlessMiddleware)
    ->middleware('sessionless.public')
    ->group(function (): void {
        Route::get('/', function () {
            return response()
                ->json([
                    'name' => 'e-hadis.net',
                    'status' => 'skeleton',
                ])
                ->header('Cache-Control', 'private, no-store');
        });

        Route::prefix('_health')->group(function (): void {
            Route::get('/live', [HealthController::class, 'live'])->name('health.live');
            Route::get('/ready', [HealthController::class, 'ready'])->name('health.ready');
        });

        // Sitemaps (TASK-0509, 0 SQL at runtime)
        Route::get('/sitemap.xml', [SitemapController::class, 'index'])
            ->middleware('throttle:public-read')
            ->name('sitemap.index');
        Route::get('/sitemaps/{shard}.xml', [SitemapController::class, 'shard'])
            ->where('shard', 'content-[0-9]+')
            ->middleware('throttle:public-read')
            ->name('sitemap.shard');

        // Public sessionless read, search, and documentation routes (TASK-0504, 0506, 0508, 0510)
        Route::prefix('{locale}')
            ->where(['locale' => '[a-z]{2,3}'])
            ->group(function (): void {
                // Path-based search (no query string, noindex, throttle:search)
                Route::get('/ara/{tail?}', [PublicSearchController::class, 'show'])
                    ->where('tail', '.*')
                    ->middleware('throttle:search')
                    ->name('public.search.tr');
                Route::get('/search/{tail?}', [PublicSearchController::class, 'show'])
                    ->where('tail', '.*')
                    ->middleware('throttle:search')
                    ->name('public.search');

                // Documentation (0 SQL, 0 runtime markdown parse)
                Route::middleware('throttle:public-read')->group(function (): void {
                    Route::get('/dokumantasyon/{slug?}', [DocumentationController::class, 'show'])
                        ->where('slug', '.*')
                        ->name('public.docs.tr');
                    Route::get('/docs/{slug?}', [DocumentationController::class, 'show'])
                        ->where('slug', '.*')
                        ->name('public.docs');

                    // Qur'an routes
                    Route::get('/kuran/{slug}/meal', [PublicQuranController::class, 'meal'])->name('public.quran.meal');
                    Route::get('/kuran/{slug}/ses', [PublicQuranController::class, 'audio'])->name('public.quran.audio');
                    Route::get('/kuran/{slug}/okunus', [PublicQuranController::class, 'transliteration'])->name('public.quran.transliteration');
                    Route::get('/kuran/{slug}/bilgi', [PublicQuranController::class, 'metadata'])->name('public.quran.metadata');
                    Route::get('/kuran/{slug}/hadisler/kapsam/{scope}', [PublicQuranController::class, 'relations'])->name('public.quran.relations.scope');
                    Route::get('/kuran/{slug}/hadisler', [PublicQuranController::class, 'relations'])->name('public.quran.relations');
                    Route::get('/kuran/{slug}/{verse?}', [PublicQuranController::class, 'surah'])->name('public.quran.surah');
                    Route::get('/quran/{slug}/{verse?}', [PublicQuranController::class, 'surah'])->name('public.quran.surah.en');

                    // Hadith & Narration routes
                    Route::get('/hadis/{slug}/isnad', [PublicHadithController::class, 'isnad'])->name('public.hadith.isnad');
                    Route::get('/hadis/{slug}/baglantilar', [PublicHadithController::class, 'relations'])->name('public.hadith.relations');
                    Route::get('/hadis/{slug}', [PublicHadithController::class, 'show'])->name('public.hadith.show');
                    Route::get('/hadith/{slug}', [PublicHadithController::class, 'show'])->name('public.hadith.show.en');
                    Route::get('/rivayet/{id}', [PublicHadithController::class, 'narration'])->name('public.narration.show');

                    // Multi-lingual comparison (TASK-0606, sessionless, noindex, max 8 sources)
                    Route::get('/mealler/karsilastir/{surah}/{verse}/{editions}', [ComparisonController::class, 'compareVerse'])
                        ->whereNumber(['surah', 'verse'])
                        ->name('public.compare.verse');

                    // Shared mixed-source reader (TASK-0703, sessionless, noindex)
                    Route::get('/okuyucu/ayet/{surah}/{verse}/{refs}', [PublicReaderController::class, 'verseSelection'])
                        ->whereNumber(['surah', 'verse'])
                        ->name('public.reader.verse');
                    Route::get('/reader/verse/{surah}/{verse}/{refs}', [PublicReaderController::class, 'verseSelection'])
                        ->whereNumber(['surah', 'verse'])
                        ->name('public.reader.verse.en');

                    // Prayer times (TASK-0705, sessionless, 0 SQL warm)
                    Route::get('/namaz-vakitleri/{country}/{city}/{method}/{yearMonth}', [PublicPrayerController::class, 'monthly'])
                        ->name('public.prayer.monthly');

                    // Person (with stable ID fallback), Work, Topic routes
                    Route::get('/raviler/id/{id}', [PublicEntityController::class, 'personByStableId'])->name('public.person.stable');
                    Route::get('/ravi/{slug}', [PublicEntityController::class, 'person'])->name('public.person.show');
                    Route::get('/narrator/{slug}', [PublicEntityController::class, 'person'])->name('public.person.show.en');
                    Route::get('/eser/{slug}', [PublicEntityController::class, 'work'])->name('public.work.show');
                    Route::get('/work/{slug}', [PublicEntityController::class, 'work'])->name('public.work.show.en');
                    Route::get('/konu/{slug}', [PublicEntityController::class, 'topic'])->name('public.topic.show');
                    Route::get('/topic/{slug}', [PublicEntityController::class, 'topic'])->name('public.topic.show.en');
                });
            });

        if (app()->environment(['local', 'testing'])) {
            Route::prefix('_test/delivery')->group(function (): void {
                Route::get('/cached/{id}', [DeliverySmokeController::class, 'cachedBytes'])->whereNumber('id');
                Route::get('/stream-html', [DeliverySmokeController::class, 'streamHtml']);
                Route::get('/stream-json', [DeliverySmokeController::class, 'streamJson']);
                Route::get('/ndjson', [DeliverySmokeController::class, 'ndjson']);
                Route::get('/sse', [DeliverySmokeController::class, 'sse']);
                Route::get('/media-range', [DeliverySmokeController::class, 'mediaRange']);
                Route::get('/no-body', [DeliverySmokeController::class, 'noBody']);
                Route::post('/zero-rtt', [DeliverySmokeController::class, 'zeroRttProbe']);
            });
        }
    });

Route::prefix('{locale}')
    ->where(['locale' => '[a-z]{2,3}'])
    ->group(function (): void {
        Route::post('/giris', [LoginController::class, 'store'])
            ->middleware('throttle:login')
            ->name('auth.login');

        Route::post('/cikis', [LoginController::class, 'destroy'])
            ->name('auth.logout');

        Route::post('/eposta-dogrula/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->whereNumber('id')
            ->name('auth.verify-email');

        Route::post('/yonetim/mfa/kur', [AdminMfaController::class, 'enroll'])
            ->middleware('verified.email')
            ->name('auth.admin-mfa.enroll');

        Route::post('/yonetim/mfa/dogrula', [AdminMfaController::class, 'verify'])
            ->middleware('verified.email')
            ->name('auth.admin-mfa.verify');

        // Authenticated contribution & private SSE routes (TASK-0602, TASK-0605)
        Route::post('/katki/teklif', [ContributionController::class, 'storeProposal'])
            ->name('contribution.proposal.store');
        Route::post('/katki/teklif/{proposalId}/oy', [ContributionController::class, 'castVote'])
            ->whereNumber('proposalId')
            ->name('contribution.proposal.vote');
        Route::get('/katki/teklif/{proposalId}/stream', [ContributionController::class, 'streamProgress'])
            ->whereNumber('proposalId')
            ->name('contribution.proposal.stream');

        // Private user reading preferences & bookmarks (TASK-0703, TASK-0706 — private, no-store)
        Route::get('/hesap/okuma-tercihleri', [UserPrivateController::class, 'getPreferences'])->name('user.preferences.show');
        Route::put('/hesap/okuma-tercihleri', [UserPrivateController::class, 'savePreferences'])->name('user.preferences.save');
        Route::get('/hesap/yer-imleri', [UserPrivateController::class, 'listBookmarks'])->name('user.bookmarks.index');
        Route::post('/hesap/yer-imleri', [UserPrivateController::class, 'storeBookmark'])->name('user.bookmarks.store');
        Route::delete('/hesap/yer-imleri/{bookmarkId}', [UserPrivateController::class, 'destroyBookmark'])
            ->whereNumber('bookmarkId')
            ->name('user.bookmarks.destroy');
    });
