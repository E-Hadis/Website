<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class PersonProjectionBuilder implements ProjectionBuilderInterface
{
    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'person' && $projectionKind === 'detail';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        if (! in_array($table, ['persons', 'person_names', 'person_roles', 'person_biographies', 'person_date_assertions', 'person_places', 'person_relationships', 'narrator_evaluations'], true)) {
            return [];
        }

        $ids = [];
        $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
        if (is_array($rawIds)) {
            foreach ($rawIds as $val) {
                if (is_numeric($val)) {
                    $ids[(int) $val] = new ProjectionTarget('person', (int) $val, 'global', 'detail');
                }
            }
        }

        return array_values($ids);
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $person = DB::connection('pgsql_direct')
            ->table('persons')
            ->where('id', $target->entityId)
            ->first([
                'id',
                'public_id',
                'canonical_name_ar',
                'display_name_fallback',
                'is_stub',
                'birth_date_summary',
                'death_date_summary',
                'identity_state',
            ]);

        if ($person === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $person->identity_state !== 'verified') {
            return BuiltProjection::unpublishable('identity_state:'.(string) $person->identity_state);
        }

        $names = DB::connection('pgsql_direct')
            ->table('person_names as pn')
            ->leftJoin('locales as l', 'l.id', '=', 'pn.locale_id')
            ->where('pn.person_id', $target->entityId)
            ->orderBy('pn.id')
            ->get(['pn.id', 'pn.name', 'pn.normalized_name', 'pn.name_type', 'pn.locale_id', 'l.code as locale_code']);

        $roles = DB::connection('pgsql_direct')
            ->table('person_roles as pr')
            ->join('person_role_types as prt', 'prt.id', '=', 'pr.role_type_id')
            ->where('pr.person_id', $target->entityId)
            ->where('pr.review_state', 'verified')
            ->orderBy('prt.code')
            ->get(['prt.code']);

        $dependencies = [];
        $formattedNames = [];
        foreach ($names as $n) {
            if ($n->locale_id !== null) {
                $dependencies[] = ['source_type' => 'locale', 'source_id' => (int) $n->locale_id];
            }
            $formattedNames[] = [
                'id' => (int) $n->id,
                'name' => (string) $n->name,
                'normalized_name' => (string) $n->normalized_name,
                'name_type' => (string) $n->name_type,
                'locale' => $n->locale_code !== null ? (string) $n->locale_code : null,
            ];
        }

        $formattedRoles = [];
        foreach ($roles as $r) {
            $formattedRoles[] = (string) $r->code;
        }

        $evaluations = DB::connection('pgsql_direct')
            ->table('narrator_evaluations as ne')
            ->join('narrator_evaluation_terms as net', 'net.id', '=', 'ne.term_id')
            ->where('ne.narrator_id', $target->entityId)
            ->orderBy('ne.id')
            ->get([
                'ne.id',
                'ne.critic_id',
                'net.code as term_code',
                'ne.original_statement',
                'ne.citation_id',
                'ne.review_state',
            ]);

        return BuiltProjection::publishable([
            'id' => (int) $person->id,
            'public_id' => (string) $person->public_id,
            'canonical_name_ar' => $person->canonical_name_ar !== null ? (string) $person->canonical_name_ar : null,
            'display_name_fallback' => (string) $person->display_name_fallback,
            'is_stub' => (bool) $person->is_stub,
            'birth_date_summary' => $person->birth_date_summary !== null ? (string) $person->birth_date_summary : null,
            'death_date_summary' => $person->death_date_summary !== null ? (string) $person->death_date_summary : null,
            'names' => $formattedNames,
            'roles' => $formattedRoles,
            'evaluations' => $evaluations->map(static fn (object $e): array => [
                'id' => (int) $e->id,
                'critic_id' => $e->critic_id !== null ? (int) $e->critic_id : null,
                'term_code' => (string) $e->term_code,
                'original_statement' => $e->original_statement !== null ? (string) $e->original_statement : null,
                'citation_id' => $e->citation_id !== null ? (int) $e->citation_id : null,
                'review_state' => (string) $e->review_state,
                'provenance_label' => $e->citation_id === null ? 'dataset_import_unverified_citation' : 'cited',
            ])->all(),
        ], $dependencies);
    }
}
