<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;

final readonly class TypesenseReport
{
    /**
     * @param  array<int, array{method: string, uri: string, source: string}>  $calls
     */
    public function __construct(
        private mixed $result,
        private array $calls,
    ) {}

    public function result(): mixed
    {
        return $this->result;
    }

    public function count(): int
    {
        return count($this->calls);
    }

    /**
     * @return array<int, array{method: string, uri: string, source: string}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    public function assertZeroTypesenseCalls(): self
    {
        if ($this->calls !== []) {
            $lines = array_map(
                static fn (array $call): string => sprintf('  [%s] %s %s', $call['source'], $call['method'], $call['uri']),
                $this->calls,
            );
            Assert::fail("Expected 0 Typesense calls, got {$this->count()}:\n".implode("\n", $lines));
        }

        Assert::assertSame(0, $this->count());

        return $this;
    }

    public function assertCount(int $expected): self
    {
        Assert::assertSame($expected, $this->count());

        return $this;
    }
}
