<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\Assert;

final readonly class RedisReport
{
    /**
     * @param  array<int, array{connection: string, command: string, parameters: array<int|string, mixed>, time_ms: float}>  $commands
     */
    public function __construct(
        private mixed $result,
        private array $commands,
    ) {}

    public function result(): mixed
    {
        return $this->result;
    }

    public function totalCalls(?string $connection = null): int
    {
        if ($connection === null) {
            return count($this->commands);
        }

        return count(array_filter(
            $this->commands,
            static fn (array $entry): bool => $entry['connection'] === $connection,
        ));
    }

    /**
     * @return array<int, array{connection: string, command: string, parameters: array<int|string, mixed>, time_ms: float}>
     */
    public function commands(?string $connection = null): array
    {
        if ($connection === null) {
            return $this->commands;
        }

        return array_values(array_filter(
            $this->commands,
            static fn (array $entry): bool => $entry['connection'] === $connection,
        ));
    }

    public function assertMaxRedisRoundTrips(int $max, ?string $connection = null): self
    {
        $actual = $this->totalCalls($connection);

        if ($actual > $max) {
            $scope = $connection ?? 'all';
            $summary = array_map(
                static fn (array $entry): string => sprintf('[%s] %s', $entry['connection'], strtoupper($entry['command'])),
                $this->commands($connection),
            );
            Assert::fail(sprintf(
                "Expected <= %d Redis round-trips (%s), got %d:\n  %s",
                $max,
                $scope,
                $actual,
                implode("\n  ", $summary),
            ));
        }

        Assert::assertLessThanOrEqual($max, $actual);

        return $this;
    }
}
