<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ContributorRole;
use App\Models\EditionContributor;
use App\Models\Person;
use App\Models\TranslationEdition;
use App\Models\TranslationEditionContributor;
use App\Models\Work;
use App\Models\WorkAuthor;
use App\Models\WorkEdition;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ContributorService
{
    public function assignWorkAuthor(
        Work $work,
        Person $person,
        string $roleCode,
        int $creditOrder = 1,
        ?string $creditedName = null,
        ?int $citationId = null,
        string $reviewState = 'draft',
    ): WorkAuthor {
        $role = $this->findRoleForScope($roleCode, 'work');

        return WorkAuthor::query()->create([
            'work_id' => $work->id,
            'person_id' => $person->id,
            'role_id' => $role->id,
            'citation_id' => $citationId,
            'credit_order' => $creditOrder,
            'credited_name' => $creditedName,
            'review_state' => $reviewState,
        ]);
    }

    public function assignEditionContributor(
        WorkEdition $edition,
        Person $person,
        string $roleCode,
        int $creditOrder = 1,
        ?string $creditedName = null,
        ?int $citationId = null,
        string $reviewState = 'draft',
    ): EditionContributor {
        $role = $this->findRoleForScope($roleCode, 'edition');

        return EditionContributor::query()->create([
            'edition_id' => $edition->id,
            'person_id' => $person->id,
            'role_id' => $role->id,
            'citation_id' => $citationId,
            'credit_order' => $creditOrder,
            'credited_name' => $creditedName,
            'review_state' => $reviewState,
        ]);
    }

    /**
     * Resolves effective credits for a work and an optional specific edition in <= 2 indexed queries.
     *
     * @return array{
     *     work_credits: list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>,
     *     edition_credits: list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>,
     *     by_role: array<string, list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>>
     * }
     */
    public function resolveCredits(Work $work, ?WorkEdition $edition = null): array
    {
        if ($edition !== null && $edition->work_id !== $work->id) {
            throw new InvalidArgumentException('Selected edition does not belong to the given work.');
        }

        $workCredits = $this->fetchScopedCredits('work_authors', 'work_id', $work->id, 'work');
        $editionCredits = $edition !== null
            ? $this->fetchScopedCredits('edition_contributors', 'edition_id', $edition->id, 'edition')
            : [];

        $byRole = [];
        foreach (array_merge($workCredits, $editionCredits) as $entry) {
            $byRole[$entry['role_code']][] = $entry;
        }

        return [
            'work_credits' => $workCredits,
            'edition_credits' => $editionCredits,
            'by_role' => $byRole,
        ];
    }

    public function assignTranslationEditionContributor(
        TranslationEdition $edition,
        Person $person,
        string $roleCode,
        int $creditOrder = 1,
        ?string $creditedName = null,
        ?int $citationId = null,
        string $reviewState = 'draft',
    ): TranslationEditionContributor {
        $role = $this->findRoleForScope($roleCode, 'edition');

        return TranslationEditionContributor::query()->create([
            'edition_id' => $edition->id,
            'person_id' => $person->id,
            'role_id' => $role->id,
            'citation_id' => $citationId,
            'credit_order' => $creditOrder,
            'credited_name' => $creditedName,
            'review_state' => $reviewState,
        ]);
    }

    /**
     * Resolves single-source credits for a translation edition (§4.2.1):
     * delegates to work/edition tables when linked, or reads direct contributors otherwise.
     *
     * @return array{
     *     edition_id: int,
     *     work_edition_id: int|null,
     *     authors: list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>,
     *     contributors: list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>,
     *     by_role: array<string, list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>>
     * }
     */
    public function resolveForTranslationEdition(TranslationEdition $edition): array
    {
        if ($edition->work_edition_id !== null) {
            /** @var WorkEdition $workEdition */
            $workEdition = WorkEdition::query()->findOrFail($edition->work_edition_id);
            /** @var Work $work */
            $work = Work::query()->findOrFail($workEdition->work_id);

            $resolved = $this->resolveCredits($work, $workEdition);

            return [
                'edition_id' => $edition->id,
                'work_edition_id' => $edition->work_edition_id,
                'authors' => $resolved['work_credits'],
                'contributors' => $resolved['edition_credits'],
                'by_role' => $resolved['by_role'],
            ];
        }

        $directContributors = $this->fetchScopedCredits(
            table: 'translation_edition_contributors',
            foreignKey: 'edition_id',
            ownerId: $edition->id,
            scope: 'translation_edition',
            tieBreakerCol: 'person_id',
        );

        $byRole = [];
        foreach ($directContributors as $entry) {
            $byRole[$entry['role_code']][] = $entry;
        }

        return [
            'edition_id' => $edition->id,
            'work_edition_id' => null,
            'authors' => [],
            'contributors' => $directContributors,
            'by_role' => $byRole,
        ];
    }

    /**
     * @return list<array{scope: string, person_id: int, public_id: string, display_name: string, role_code: string, credit_order: int, citation_id: int|null}>
     */
    private function fetchScopedCredits(
        string $table,
        string $foreignKey,
        int $ownerId,
        string $scope,
        string $tieBreakerCol = 'id',
    ): array {
        $rows = DB::table($table)
            ->join('persons', 'persons.id', '=', "{$table}.person_id")
            ->join('contributor_roles', 'contributor_roles.id', '=', "{$table}.role_id")
            ->where("{$table}.{$foreignKey}", $ownerId)
            ->orderBy("{$table}.credit_order")
            ->orderBy("{$table}.{$tieBreakerCol}")
            ->get([
                'persons.id AS person_id',
                'persons.public_id AS public_id',
                'persons.display_name_fallback AS fallback_name',
                'contributor_roles.code AS role_code',
                "{$table}.credit_order",
                "{$table}.credited_name",
                "{$table}.citation_id",
            ]);

        $credits = [];
        foreach ($rows as $row) {
            $creditedName = is_string($row->credited_name) ? trim($row->credited_name) : '';
            $credits[] = [
                'scope' => $scope,
                'person_id' => (int) $row->person_id,
                'public_id' => (string) $row->public_id,
                'display_name' => $creditedName !== '' ? $creditedName : (string) $row->fallback_name,
                'role_code' => (string) $row->role_code,
                'credit_order' => (int) $row->credit_order,
                'citation_id' => $row->citation_id !== null ? (int) $row->citation_id : null,
            ];
        }

        return $credits;
    }

    private function findRoleForScope(string $roleCode, string $requiredScope): ContributorRole
    {
        $role = ContributorRole::query()->where('code', $roleCode)->first();

        if (! $role instanceof ContributorRole) {
            throw new InvalidArgumentException("Unknown contributor role code: {$roleCode}");
        }

        if ($role->scope_policy !== $requiredScope && $role->scope_policy !== 'both') {
            throw new InvalidArgumentException(
                "Contributor role '{$roleCode}' (scope_policy={$role->scope_policy}) cannot be assigned at {$requiredScope} scope."
            );
        }

        return $role;
    }
}
