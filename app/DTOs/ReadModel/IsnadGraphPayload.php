<?php

declare(strict_types=1);

namespace App\DTOs\ReadModel;

final readonly class IsnadGraphPayload
{
    /**
     * @param  list<array{id: string, person_id: ?int, label: string, role: string, stub: bool}>  $nodes
     * @param  list<array{from: string, to: string, chain_ids: list<int>, narration_ids: list<int>, transmission_terms: list<string>, weight: int}>  $edges
     * @param  list<array{id: int, narration_id: int, ordered_node_ids: list<string>, source_refs: list<string>, completeness: string, cyclic: bool}>  $chains
     */
    public function __construct(
        public int $hadithId,
        public bool $hasIsnad,
        public bool $truncated,
        public ?int $nextCursor,
        public array $nodes,
        public array $edges,
        public array $chains,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'hadith_id' => $this->hadithId,
            'has_isnad' => $this->hasIsnad,
            'truncated' => $this->truncated,
            'next_cursor' => $this->nextCursor,
            'summary' => [
                'node_count' => count($this->nodes),
                'edge_count' => count($this->edges),
                'chain_count' => count($this->chains),
            ],
            'nodes' => $this->nodes,
            'edges' => $this->edges,
            'chains' => $this->chains,
        ];
    }
}
