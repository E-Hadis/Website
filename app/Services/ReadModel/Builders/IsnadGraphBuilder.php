<?php

declare(strict_types=1);

namespace App\Services\ReadModel\Builders;

use App\DTOs\ReadModel\IsnadGraphPayload;
use App\Models\OutboxEvent;
use App\Services\ReadModel\BuiltProjection;
use App\Services\ReadModel\ProjectionBuilderInterface;
use App\Services\ReadModel\ProjectionTarget;
use Illuminate\Support\Facades\DB;

final class IsnadGraphBuilder implements ProjectionBuilderInterface
{
    public const LARGE_GRAPH_NODE_THRESHOLD = 200;

    public function supports(string $entityType, string $projectionKind): bool
    {
        return $entityType === 'hadith' && $projectionKind === 'graph';
    }

    public function resolveTargetsFromOutbox(OutboxEvent $event): array
    {
        $table = (string) ($event->payload['table'] ?? '');
        $hadithIds = [];
        $conn = DB::connection('pgsql_direct');

        if (in_array($table, ['isnad_chains', 'isnad_nodes', 'isnad_edges', 'isnad_defects'], true)) {
            $chainIds = [];
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $chainIds[(int) $val] = (int) $val;
                    }
                }
            }

            if ($chainIds !== []) {
                $rows = $conn->table('isnad_chains as ic')
                    ->join('hadith_group_members as hgm', 'hgm.narration_id', '=', 'ic.narration_id')
                    ->whereIn('ic.id', array_values($chainIds))
                    ->pluck('hgm.hadith_id');

                foreach ($rows as $hid) {
                    if (is_numeric($hid)) {
                        $hadithIds[(int) $hid] = (int) $hid;
                    }
                }
            }
        } elseif ($table === 'hadith_group_members' || $table === 'hadiths') {
            $rawIds = $event->payload['entity_ids'] ?? [$event->aggregate_id];
            if (is_array($rawIds)) {
                foreach ($rawIds as $val) {
                    if (is_numeric($val)) {
                        $hadithIds[(int) $val] = (int) $val;
                    }
                }
            }
        }

        $targets = [];
        foreach ($hadithIds as $id) {
            $targets[] = new ProjectionTarget('hadith', $id, 'global', 'graph');
        }

        return $targets;
    }

    public function build(ProjectionTarget $target): BuiltProjection
    {
        $conn = DB::connection('pgsql_direct');
        $hadith = $conn->table('hadiths')->where('id', $target->entityId)->first(['id', 'state']);

        if ($hadith === null) {
            return BuiltProjection::unpublishable('deleted');
        }

        if ((string) $hadith->state !== 'published') {
            return BuiltProjection::unpublishable('state:'.(string) $hadith->state);
        }

        $narrationIds = $conn->table('hadith_group_members')
            ->where('hadith_id', $target->entityId)
            ->pluck('narration_id')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $chains = $narrationIds !== []
            ? $conn->table('isnad_chains')
                ->whereIn('narration_id', $narrationIds)
                ->orderBy('id')
                ->get(['id', 'narration_id', 'source_chain_key', 'completeness'])
            : collect();

        if ($chains->isEmpty()) {
            $empty = new IsnadGraphPayload(
                hadithId: $target->entityId,
                hasIsnad: false,
                truncated: false,
                nextCursor: null,
                nodes: [],
                edges: [],
                chains: [],
            );

            return BuiltProjection::publishable($empty->toArray(), [
                ['source_type' => 'hadith', 'source_id' => $target->entityId],
            ]);
        }

        $chainIds = $chains->pluck('id')->map(static fn (mixed $v): int => (int) $v)->all();

        $nodeRows = $conn->table('isnad_nodes as n')
            ->leftJoin('persons as p', 'p.id', '=', 'n.person_id')
            ->whereIn('n.chain_id', $chainIds)
            ->orderBy('n.chain_id')
            ->orderByDesc('n.position')
            ->orderBy('n.occurrence')
            ->get([
                'n.id',
                'n.chain_id',
                'n.position',
                'n.occurrence',
                'n.person_id',
                'n.original_name',
                'n.node_role',
                'p.canonical_name_ar',
                'p.display_name_fallback',
                'p.is_stub',
            ]);

        $edgeRows = $conn->table('isnad_edges as e')
            ->leftJoin('transmission_terms as tt', 'tt.id', '=', 'e.transmission_term_id')
            ->whereIn('e.chain_id', $chainIds)
            ->orderBy('e.id')
            ->get(['e.chain_id', 'e.from_node_id', 'e.to_node_id', 'tt.code as term_code']);

        $chainToNarration = [];
        foreach ($chains as $c) {
            $chainToNarration[(int) $c->id] = (int) $c->narration_id;
        }

        /** @var array<int, string> $dbNodeToGraphNodeId */
        $dbNodeToGraphNodeId = [];
        /** @var array<string, array{id: string, person_id: ?int, label: string, role: string, stub: bool}> $graphNodes */
        $graphNodes = [];
        /** @var array<int, list<string>> $chainOrderedNodes */
        $chainOrderedNodes = [];
        /** @var array<int, array{source_type: string, source_id: int}> $dependencies */
        $dependencies = [
            ['source_type' => 'hadith', 'source_id' => $target->entityId],
        ];
        $seenPersonDeps = [];

        foreach ($nodeRows as $nr) {
            $nodeDbId = (int) $nr->id;
            $chainId = (int) $nr->chain_id;
            $personId = $nr->person_id !== null ? (int) $nr->person_id : null;

            // Only nodes with a resolved person_id merge visually; anonymous nodes stay chain-scoped (§4.4).
            $graphNodeId = $personId !== null
                ? 'p:'.$personId
                : 'anon:'.$chainId.':'.$nodeDbId;

            $dbNodeToGraphNodeId[$nodeDbId] = $graphNodeId;
            $chainOrderedNodes[$chainId][] = $graphNodeId;

            if (! isset($graphNodes[$graphNodeId])) {
                $label = $personId !== null
                    ? (string) ($nr->canonical_name_ar ?? $nr->display_name_fallback ?? ('person#'.$personId))
                    : (string) ($nr->original_name ?? 'unknown');

                $graphNodes[$graphNodeId] = [
                    'id' => $graphNodeId,
                    'person_id' => $personId,
                    'label' => $label,
                    'role' => (string) $nr->node_role,
                    'stub' => $personId === null ? true : (bool) $nr->is_stub,
                ];
            }

            if ($personId !== null && ! isset($seenPersonDeps[$personId])) {
                $seenPersonDeps[$personId] = true;
                $dependencies[] = ['source_type' => 'person', 'source_id' => $personId];
            }
        }

        // Aggregate ONLY real attested edges — never synthesize cross-chain edges (§4.4).
        /** @var array<string, array{from: string, to: string, chain_ids: array<int, int>, narration_ids: array<int, int>, transmission_terms: array<string, string>, weight: int}> $edgeMap */
        $edgeMap = [];
        foreach ($edgeRows as $er) {
            $fromGraph = $dbNodeToGraphNodeId[(int) $er->from_node_id] ?? null;
            $toGraph = $dbNodeToGraphNodeId[(int) $er->to_node_id] ?? null;
            if ($fromGraph === null || $toGraph === null || $fromGraph === $toGraph) {
                continue;
            }

            $chainId = (int) $er->chain_id;
            $narrationId = $chainToNarration[$chainId] ?? 0;
            $key = $fromGraph.'->'.$toGraph;

            if (! isset($edgeMap[$key])) {
                $edgeMap[$key] = [
                    'from' => $fromGraph,
                    'to' => $toGraph,
                    'chain_ids' => [],
                    'narration_ids' => [],
                    'transmission_terms' => [],
                    'weight' => 0,
                ];
            }

            $edgeMap[$key]['chain_ids'][$chainId] = $chainId;
            if ($narrationId > 0) {
                $edgeMap[$key]['narration_ids'][$narrationId] = $narrationId;
            }
            if (is_string($er->term_code) && $er->term_code !== '') {
                $edgeMap[$key]['transmission_terms'][$er->term_code] = $er->term_code;
            }
            $edgeMap[$key]['weight']++;
        }

        $formattedEdges = [];
        foreach ($edgeMap as $e) {
            $formattedEdges[] = [
                'from' => $e['from'],
                'to' => $e['to'],
                'chain_ids' => array_values($e['chain_ids']),
                'narration_ids' => array_values($e['narration_ids']),
                'transmission_terms' => array_values($e['transmission_terms']),
                'weight' => $e['weight'],
            ];
        }

        $formattedChains = [];
        foreach ($chains as $c) {
            $cid = (int) $c->id;
            $formattedChains[] = [
                'id' => $cid,
                'narration_id' => (int) $c->narration_id,
                'ordered_node_ids' => $chainOrderedNodes[$cid] ?? [],
                'source_refs' => [(string) $c->source_chain_key],
                'completeness' => (string) $c->completeness,
                'cyclic' => (string) $c->completeness === 'cyclic_flagged',
            ];
        }

        // Large graph pagination / summary guard (§4.4 / TASK-0302).
        $nodeList = array_values($graphNodes);
        $truncated = false;
        $nextCursor = null;
        if (count($nodeList) > self::LARGE_GRAPH_NODE_THRESHOLD) {
            $truncated = true;
            $nodeList = array_slice($nodeList, 0, self::LARGE_GRAPH_NODE_THRESHOLD);
            $nextCursor = count($formattedChains) > 20 ? $formattedChains[19]['id'] : null;
            $formattedChains = array_slice($formattedChains, 0, 20);
        }

        $payload = new IsnadGraphPayload(
            hadithId: $target->entityId,
            hasIsnad: true,
            truncated: $truncated,
            nextCursor: $nextCursor,
            nodes: $nodeList,
            edges: $formattedEdges,
            chains: $formattedChains,
        );

        return BuiltProjection::publishable($payload->toArray(), $dependencies);
    }
}
