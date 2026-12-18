<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\ReadModel\PublicReadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class PublicQuranController
{
    public function __construct(
        private readonly PublicReadService $reader,
    ) {}

    public function surah(Request $request, string $locale, string $slug, ?string $verse = null): Response
    {
        if ($verse !== null && (! ctype_digit($verse) || (int) $verse < 1)) {
            return response()->json(['error' => 'invalid_verse_number'], 422, ['Cache-Control' => 'private, no-store']);
        }

        if ($request->header('X-Inertia') !== null || str_contains((string) $request->header('Accept', ''), 'text/html')) {
            return $this->renderSurahPage($request, $locale, $slug);
        }

        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_surah', $verse);
    }

    private function renderSurahPage(Request $request, string $locale, string $slug): Response
    {
        $conn = DB::connection('pgsql_direct');
        $surahNumber = null;

        if (ctype_digit($slug)) {
            $surahNumber = (int) $slug;
        } elseif (preg_match('/^sure-(\d+)$/i', $slug, $m) === 1) {
            $surahNumber = (int) $m[1];
        } elseif (strtolower($slug) === 'fatiha' || strtolower($slug) === 'al-fatihah') {
            $surahNumber = 1;
        }

        $surahQuery = $conn->table('quran_surahs');
        $surahRow = $surahNumber !== null
            ? $surahQuery->where('number', $surahNumber)->first()
            : $surahQuery->where('number', 1)->first();

        if ($surahRow === null) {
            return response()->json(['error' => 'surah_not_found'], 404, ['Cache-Control' => 'private, no-store']);
        }

        $surahId = (int) $surahRow->id;
        $names = $conn->table('quran_surah_names as qsn')
            ->join('locales as l', 'l.id', '=', 'qsn.locale_id')
            ->where('qsn.surah_id', $surahId)
            ->pluck('qsn.name', 'l.code')
            ->all();

        $editions = $conn->table('translation_editions as te')
            ->join('locales as l', 'l.id', '=', 'te.locale_id')
            ->where('te.state', 'published')
            ->orderBy('te.id')
            ->get(['te.id', 'te.title', 'l.code as locale'])
            ->map(static fn ($e): array => [
                'id' => (int) $e->id,
                'title' => (string) $e->title,
                'locale' => (string) $e->locale,
            ])->all();

        $verseRows = $conn->table('quran_verses as qv')
            ->leftJoin('quran_verse_texts as qvt', 'qvt.verse_id', '=', 'qv.id')
            ->where('qv.surah_id', $surahId)
            ->orderBy('qv.verse_number')
            ->get(['qv.id', 'qv.verse_number', 'qvt.id as verse_text_id', 'qvt.exact_text']);

        $verseTextIds = $verseRows->pluck('verse_text_id')->filter()->map(static fn ($id): int => (int) $id)->all();

        $translitByVerseText = $verseTextIds === [] ? [] : $conn->table('quran_transliterations as qt')
            ->join('transliteration_schemes as ts', 'ts.id', '=', 'qt.scheme_id')
            ->whereIn('qt.verse_text_id', $verseTextIds)
            ->where('ts.code', 'tr_latn_owner_v1')
            ->pluck('qt.text', 'qt.verse_text_id')
            ->all();

        $translationsByVerseText = [];
        if ($verseTextIds !== []) {
            $tRows = $conn->table('translation_targets as tt')
                ->join('translation_publications as tp', 'tp.target_id', '=', 'tt.id')
                ->join('translation_revisions as tr', 'tr.id', '=', 'tp.current_revision_id')
                ->join('translation_editions as te', 'te.id', '=', 'tt.edition_id')
                ->whereIn('tt.verse_text_id', $verseTextIds)
                ->orderBy('tt.edition_id')
                ->get(['tt.verse_text_id', 'tt.edition_id', 'te.title as edition_title', 'tr.text']);

            foreach ($tRows as $tr) {
                $translationsByVerseText[(int) $tr->verse_text_id][] = [
                    'edition_id' => (int) $tr->edition_id,
                    'edition_title' => (string) $tr->edition_title,
                    'text' => (string) $tr->text,
                ];
            }
        }

        $verses = [];
        foreach ($verseRows as $vr) {
            $vid = (int) $vr->id;
            $vtid = (int) ($vr->verse_text_id ?? 0);
            $verses[] = [
                'id' => $vid,
                'verse_number' => (int) $vr->verse_number,
                'arabic_text' => (string) ($vr->exact_text ?? ''),
                'transliteration' => (string) ($translitByVerseText[$vtid] ?? ''),
                'translations' => $translationsByVerseText[$vtid] ?? [],
            ];
        }

        app()->setLocale(strtolower($locale));

        return Inertia::render('Quran/SurahShow', [
            'locale' => strtolower($locale),
            'surah' => [
                'id' => $surahId,
                'number' => (int) $surahRow->number,
                'canonical_verse_count' => (int) $surahRow->canonical_verse_count,
                'revelation_type' => (string) ($surahRow->revelation_type ?? 'meccan'),
                'name_tr' => (string) ($names['tr'] ?? ''),
                'name_ar' => (string) ($names['ar'] ?? ''),
            ],
            'verses' => $verses,
            'editions' => $editions,
            'selectedEditionId' => $editions[0]['id'] ?? null,
        ])->toResponse($request);
    }

    public function meal(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_meal');
    }

    public function audio(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_audio_manifest');
    }

    public function transliteration(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_transliteration');
    }

    public function metadata(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'quran_metadata');
    }

    public function relations(Request $request, string $locale, string $slug, ?string $scope = null): Response
    {
        if ($scope !== null && ! in_array($scope, ['sure', 'ayet', 'surah', 'verse'], true)) {
            return response()->json(['error' => 'invalid_scope'], 422, ['Cache-Control' => 'private, no-store']);
        }

        $suffix = $scope !== null ? "hadisler/kapsam/{$scope}" : 'hadisler';

        return $this->reader->resolveAndServe($request, $locale, 'quran_surah', $slug, 'scripture_relation_surah', $suffix);
    }
}
