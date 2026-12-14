<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Services\Reader\ReadingSelectionService;
use App\Services\User\BookmarkService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class UserPrivateController
{
    public function __construct(
        private readonly ReadingSelectionService $reader,
        private readonly BookmarkService $bookmarks,
    ) {}

    public function getPreferences(Request $request): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json($this->reader->getUserPreferences((int) $user->id), 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function savePreferences(Request $request): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        /** @var list<int> $localeIds */
        $localeIds = array_map('intval', (array) $request->input('locale_ids', []));
        $rawRefs = (string) $request->input('refs', '');
        $editions = [];
        if ($rawRefs !== '') {
            try {
                foreach ($this->reader->parseTypedRefs($rawRefs) as $r) {
                    $editions[] = ['type' => $r['type'], 'id' => $r['id']];
                }
            } catch (InvalidArgumentException $e) {
                return response()->json(['error' => 'invalid_refs', 'message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
            }
        }

        $this->reader->saveUserPreferences(
            userId: (int) $user->id,
            localeIds: $localeIds,
            editions: $editions,
            viewMode: (string) $request->input('default_view_mode', 'stacked'),
            showArabic: (bool) $request->input('show_arabic', true),
            showTransliteration: (bool) $request->input('show_transliteration', false),
            showWarnings: (bool) $request->input('show_warnings', true),
        );

        return response()->json($this->reader->getUserPreferences((int) $user->id), 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function listBookmarks(Request $request): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json([
            'items' => $this->bookmarks->listForUser((int) $user->id),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function storeBookmark(Request $request): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        try {
            $id = $this->bookmarks->upsert(
                userId: (int) $user->id,
                entityType: (string) $request->input('entity_type', ''),
                entityId: (int) $request->input('entity_id', 0),
                folder: (string) $request->input('folder', 'default'),
                note: $request->has('note') ? (string) $request->input('note') : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid_bookmark', 'message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json(['id' => $id], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function destroyBookmark(Request $request, string $locale, int $bookmarkId): Response
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['error' => 'unauthenticated'], 401, ['Cache-Control' => 'private, no-store']);
        }

        if (! $this->bookmarks->deleteForUser((int) $user->id, $bookmarkId)) {
            return response()->json(['error' => 'not_found'], 404, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json(['deleted' => true], 200, ['Cache-Control' => 'private, no-store']);
    }
}
