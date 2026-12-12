<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

final class QueryCounter
{
    private static ?object $registeredDispatcher = null;

    /**
     * @var array<int, array<int, array{connection: string, sql: string, bindings: array<int|string, mixed>, time_ms: float, caller: string}>>
     */
    private static array $frames = [];

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     */
    public static function measure(callable $fn): QueryReport
    {
        self::ensureListenerRegistered();

        $framesBefore = count(self::$frames);
        self::$frames[] = [];

        try {
            $result = $fn();
        } finally {
            $captured = count(self::$frames) > $framesBefore ? array_pop(self::$frames) : [];
        }

        return new QueryReport($result, $captured);
    }

    private static function ensureListenerRegistered(): void
    {
        $events = Container::getInstance()->make('events');

        if (self::$registeredDispatcher === $events) {
            return;
        }

        DB::listen(static function (QueryExecuted $event): void {
            if (self::$frames === []) {
                return;
            }

            $entry = [
                'connection' => (string) $event->connectionName,
                'sql' => $event->sql,
                'bindings' => $event->bindings,
                'time_ms' => (float) ($event->time ?? 0.0),
                'caller' => self::findCaller(),
            ];

            foreach (self::$frames as $idx => $_) {
                self::$frames[$idx][] = $entry;
            }
        });

        self::$registeredDispatcher = $events;
    }

    private static function findCaller(): string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);

        foreach ($trace as $frame) {
            $file = $frame['file'] ?? '';
            if ($file === '' || str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR) || str_ends_with($file, 'QueryCounter.php')) {
                continue;
            }

            $line = $frame['line'] ?? 0;

            return "{$file}:{$line}";
        }

        return 'unknown';
    }
}
