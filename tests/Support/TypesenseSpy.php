<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Typesense\Client;

final class TypesenseSpy
{
    private static ?object $registeredDispatcher = null;

    /**
     * @var array<int, array<int, array{method: string, uri: string, source: string}>>
     */
    private static array $frames = [];

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     */
    public static function measure(callable $fn): TypesenseReport
    {
        self::ensureListenerRegistered();

        $framesBefore = count(self::$frames);
        self::$frames[] = [];

        try {
            $result = $fn();
        } finally {
            $captured = count(self::$frames) > $framesBefore ? array_pop(self::$frames) : [];
        }

        return new TypesenseReport($result, $captured);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function makeClient(array $overrides = []): Client
    {
        $host = (string) config('search.typesense.host', 'typesense');
        $port = (int) config('search.typesense.port', 8108);
        $protocol = (string) config('search.typesense.protocol', 'http');
        $apiKey = (string) (config('search.typesense.write_key') ?: config('search.typesense.search_key'));

        $config = array_merge([
            'api_key' => $apiKey,
            'nodes' => [
                [
                    'host' => $host,
                    'port' => $port,
                    'protocol' => $protocol,
                ],
            ],
            'connection_timeout_seconds' => 3,
            'client' => new TypesenseSpyHttpClient,
        ], $overrides);

        return new Client($config);
    }

    public static function recordCall(string $method, string $uri, string $source): void
    {
        if (self::$frames === []) {
            return;
        }

        $entry = [
            'method' => strtoupper($method),
            'uri' => $uri,
            'source' => $source,
        ];

        foreach (self::$frames as $idx => $_) {
            self::$frames[$idx][] = $entry;
        }
    }

    private static function ensureListenerRegistered(): void
    {
        $events = Container::getInstance()->make('events');

        if (self::$registeredDispatcher === $events) {
            return;
        }

        Event::listen(RequestSending::class, static function (RequestSending $event): void {
            if (self::$frames === []) {
                return;
            }

            $url = $event->request->url();
            $host = (string) parse_url($url, PHP_URL_HOST);
            $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);

            $tsHost = (string) config('search.typesense.host', 'typesense');
            $tsPort = (int) config('search.typesense.port', 8108);

            if ($host === $tsHost && $port === $tsPort) {
                self::recordCall($event->request->method(), $url, 'laravel-http');
            }
        });

        self::$registeredDispatcher = $events;
    }
}
