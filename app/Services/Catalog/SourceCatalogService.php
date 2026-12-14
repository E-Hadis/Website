<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;

/**
 * Role-aware source & translation catalog service (TASK-0704).
 * Strictly separates author vs translator vs commentator roles (0 cross-scope false positives).
 */
final class SourceCatalogService
{
    /**
     * Paginated list of published translation editions filtered by optional locale code.
     *
     * @return array{total: int, page: int, per_page: int, items: list<array<string, mixed>>}
     */
    public function listTranslationEditions(?string $localeCode = null, int $page = 1, int $perPage = 25): array
    {
        $page = max(1, $page);
        $perPage = min(50, max(1, $perPage));
        $conn = DB::connection('pgsql_direct');

        $query = $conn->table('translation_editions as te')
            ->join('locales as l', 'l.id', '=', 'te.locale_id')
            ->where('te.state', 'published');

        if ($localeCode !== null && $localeCode !== '') {
            $query->where('l.code', strtolower(trim($localeCode)));
        }

        $total = (clone $query)->count();
        $rows = $query->orderBy('te.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get(['te.id', 'te.code', 'te.title', 'te.kind', 'l.code as locale']);

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row->id,
                'ref' => 't-'.(int) $row->id,
                'code' => (string) $row->code,
                'title' => (string) $row->title,
                'kind' => (string) $row->kind,
                'locale' => (string) $row->locale,
            ];
        }

        return [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'items' => $items,
        ];
    }

    /**
     * Role-aware work lookup by person & exact contributor role code (e.g. 'author' vs 'translator' vs 'commentator').
     * Guarantees zero cross-scope false positives: filtering by 'translator' NEVER returns works where person is only 'author'.
     *
     * @return list<array{work_id: int, ref: string, title: string, role_code: string}>
     */
    public function listWorksByPersonRole(int $personId, string $roleCode): array
    {
        $conn = DB::connection('pgsql_direct');

        $rows = $conn->table('work_authors as wa')
            ->join('contributor_roles as cr', 'cr.id', '=', 'wa.role_id')
            ->join('works as w', 'w.id', '=', 'wa.work_id')
            ->leftJoin('work_titles as wt', static function ($join): void {
                $join->on('wt.work_id', '=', 'w.id')
                    ->where('wt.title_type', '=', 'primary');
            })
            ->where('wa.person_id', $personId)
            ->where('cr.code', strtolower(trim($roleCode)))
            ->orderBy('w.id')
            ->get(['w.id', 'wt.title', 'cr.code as role_code']);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'work_id' => (int) $row->id,
                'ref' => 'w-'.(int) $row->id,
                'title' => (string) ($row->title ?? 'Work #'.(int) $row->id),
                'role_code' => (string) $row->role_code,
            ];
        }

        return $out;
    }
}
