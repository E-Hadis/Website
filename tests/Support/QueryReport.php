<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;

final readonly class QueryReport
{
    /**
     * @param  array<int, array{connection: string, sql: string, bindings: array<int|string, mixed>, time_ms: float, caller: string}>  $queries
     */
    public function __construct(
        private mixed $result,
        private array $queries,
    ) {}

    public function result(): mixed
    {
        return $this->result;
    }

    public function count(): int
    {
        return count($this->queries);
    }

    /**
     * @return array<int, array{connection: string, sql: string, bindings: array<int|string, mixed>, time_ms: float, caller: string}>
     */
    public function queries(): array
    {
        return $this->queries;
    }

    public function assertZeroSql(): self
    {
        if ($this->queries !== []) {
            Assert::fail($this->formatFailure("Expected 0 SQL queries, got {$this->count()}:"));
        }

        Assert::assertSame(0, $this->count());

        return $this;
    }

    public function assertCount(int $expected): self
    {
        if ($this->count() !== $expected) {
            Assert::fail($this->formatFailure("Expected {$expected} SQL query(ies), got {$this->count()}:"));
        }

        Assert::assertSame($expected, $this->count());

        return $this;
    }

    public function assertQueryCountLessThanOrEqual(int $max): self
    {
        if ($this->count() > $max) {
            Assert::fail($this->formatFailure("Expected <= {$max} SQL queries, got {$this->count()}:"));
        }

        Assert::assertLessThanOrEqual($max, $this->count());

        return $this;
    }

    private function formatFailure(string $header): string
    {
        $lines = [$header];

        foreach ($this->queries as $i => $query) {
            $bindingsJson = json_encode($query['bindings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
            $lines[] = sprintf(
                '  #%d [%s] (%.2f ms) %s | bindings=%s | at %s',
                $i + 1,
                $query['connection'],
                $query['time_ms'],
                $query['sql'],
                $bindingsJson,
                $query['caller'],
            );
        }

        return implode("\n", $lines);
    }
}
