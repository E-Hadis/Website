<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

final class RedisMonitor
{
    private static ?object $registeredDispatcher = null;

    /**
     * @var array<int, array<int, array{connection: string, command: string, parameters: array<int|string, mixed>, time_ms: float}>>
     */
    private static array $frames = [];

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     */
    public static function measure(callable $fn): RedisReport
    {
        self::ensureListenerRegistered();

        $framesBefore = count(self::$frames);
        self::$frames[] = [];

        try {
            $result = $fn();
        } finally {
            $captured = count(self::$frames) > $framesBefore ? array_pop(self::$frames) : [];
        }

        return new RedisReport($result, $captured);
    }

    private static function ensureListenerRegistered(): void
    {
        /** @var Dispatcher $events */
        $events = Container::getInstance()->make('events');

        Redis::enableEvents();

        foreach (['cache', 'queue', 'state'] as $connName) {
            $connection = Redis::connection($connName);
            if ($connection->getEventDispatcher() !== $events) {
                $connection->setEventDispatcher($events);
            }
        }

        if (self::$registeredDispatcher === $events) {
            return;
        }

        Event::listen(CommandExecuted::class, static function (CommandExecuted $event): void {
            if (self::$frames === []) {
                return;
            }

            $entry = [
                'connection' => (string) ($event->connectionName ?? 'default'),
                'command' => (string) $event->command,
                'parameters' => $event->parameters,
                'time_ms' => (float) ($event->time ?? 0.0),
            ];

            foreach (self::$frames as $idx => $_) {
                self::$frames[$idx][] = $entry;
            }
        });

        self::$registeredDispatcher = $events;
    }
}
