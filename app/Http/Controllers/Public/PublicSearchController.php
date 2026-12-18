<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\Search\SearchPath;
use App\Services\Search\SearchService;
use App\Services\Search\SearchUnavailableException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class PublicSearchController
{
    public function __construct(
        private readonly SearchPath $searchPath,
        private readonly SearchService $searchService,
    ) {}

    public function show(Request $request, string $locale, ?string $tail = null): Response
    {
        try {
            $query = $this->searchPath->parse($locale, $tail);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => 'invalid_search_path',
                'message' => $e->getMessage(),
            ], 422, [
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, follow',
            ]);
        }

        try {
            $result = $this->searchService->search($query);
        } catch (SearchUnavailableException) {
            return response()->json([
                'error' => 'search_unavailable',
                'message' => 'Search engine is temporarily unavailable.',
            ], 503, [
                'Retry-After' => '5',
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, follow',
            ]);
        }

        $canonicalPath = $this->searchPath->build($query);
        $props = [
            'locale' => strtolower($locale),
            'canonical_path' => $canonicalPath,
            'query' => [
                'locale' => $query->locale,
                'term' => $query->term,
                'filters' => $query->filters,
                'mode' => $query->mode,
                'sort' => $query->sort,
                'page' => $query->page,
                'per_page' => $query->perPage,
            ],
            'result' => $result,
        ];

        if ($request->header('X-Inertia') !== null || str_contains((string) $request->header('Accept', ''), 'text/html')) {
            app()->setLocale(strtolower($locale));

            $resp = Inertia::render('Search', $props)->toResponse($request);
            $resp->headers->add([
                'Cache-Control' => 'public, max-age=60, s-maxage=300',
                'Vary' => 'Accept-Encoding, X-Inertia',
                'X-Robots-Tag' => 'noindex, follow',
            ]);

            return $resp;
        }

        return response()->json($props, 200, [
            'Cache-Control' => 'public, max-age=60, s-maxage=300',
            'Vary' => 'Accept-Encoding, X-Inertia',
            'X-Robots-Tag' => 'noindex, follow',
        ]);
    }
}
