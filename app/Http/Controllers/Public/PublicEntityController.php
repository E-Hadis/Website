<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Services\ReadModel\PublicReadService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicEntityController
{
    public function __construct(
        private readonly PublicReadService $reader,
    ) {}

    public function person(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'person', $slug, 'person_detail');
    }

    public function personByStableId(Request $request, string $locale, string $id): Response
    {
        if (! ctype_digit($id) || (int) $id < 1) {
            return response()->json(['error' => 'invalid_person_id'], 422, ['Cache-Control' => 'private, no-store']);
        }

        return $this->reader->serveByEntityId($request, $locale, 'person', $id, 'person_detail');
    }

    public function work(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'work', $slug, 'work_detail');
    }

    public function topic(Request $request, string $locale, string $slug): Response
    {
        return $this->reader->resolveAndServe($request, $locale, 'topic', $slug, 'topic_detail');
    }
}
