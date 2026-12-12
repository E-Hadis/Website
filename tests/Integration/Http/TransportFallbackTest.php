<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use Tests\Integration\IntegrationTestCase;

final class TransportFallbackTest extends IntegrationTestCase
{
    public function test_real_octane_streams_ndjson_progressively_before_completion(): void
    {
        $url = 'http://127.0.0.1:8000/_test/delivery/ndjson?count=3&delay_ms=140';
        $proc = proc_open(
            ['curl', '-sS', '-N', '--http1.1', $url],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);

        $chunks = [];
        $deadline = microtime(true) + 10.0;

        while (! feof($pipes[1]) && microtime(true) < $deadline) {
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1, 0);
            if ($ready !== false && $ready > 0) {
                $data = fread($pipes[1], 8192);
                if (is_string($data) && $data !== '') {
                    $chunks[] = ['t' => microtime(true), 'data' => $data];
                }
            }
        }

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        $this->assertSame(0, $exitCode, "curl streaming failed: {$stderr}");
        $fullBody = implode('', array_column($chunks, 'data'));
        $this->assertStringContainsString('"seq":1', $fullBody);
        $this->assertStringContainsString('"status":"completed"', $fullBody);
        $this->assertGreaterThanOrEqual(2, count($chunks), 'Expected progressive chunked arrivals from FrankenPHP/Octane.');

        $deltaMs = ($chunks[count($chunks) - 1]['t'] - $chunks[0]['t']) * 1000.0;
        $this->assertGreaterThanOrEqual(120.0, $deltaMs, 'First chunk must reach client measurably before terminal chunk finishes.');
    }

    public function test_http11_and_http2_fallback_etag_zero_rtt_and_early_client_abort_against_octane(): void
    {
        // 1) HTTP/1.1 + If-None-Match 304 on stream-html
        [$code11, $headers11] = $this->runCurl(['--http1.1', '-sS', '-D', '-', '-o', '/dev/null', 'http://127.0.0.1:8000/_test/delivery/stream-html?delay_ms=0']);
        $this->assertSame(0, $code11);
        $this->assertStringContainsString('200', $headers11);
        $this->assertStringContainsString('W/"smoke-html-v1"', $headers11);

        [$code304, $headers304] = $this->runCurl(['--http1.1', '-sS', '-D', '-', '-o', '/dev/null', '-H', 'If-None-Match: W/"smoke-html-v1"', 'http://127.0.0.1:8000/_test/delivery/stream-html?delay_ms=0']);
        $this->assertSame(0, $code304);
        $this->assertStringContainsString('304', $headers304);

        // 2) HTTP/2 client request against origin (falls back gracefully to h2c/h1.1 without failure)
        [$codeHttp2, $headersHttp2] = $this->runCurl(['--http2', '-sS', '-D', '-', '-o', '/dev/null', 'http://127.0.0.1:8000/_health/live']);
        $this->assertSame(0, $codeHttp2);
        $this->assertStringContainsString('200', $headersHttp2);

        // 3) QUIC Early-Data: 1 rejection (425 Too Early) on live FrankenPHP
        [$code425, $headers425] = $this->runCurl(['--http1.1', '-sS', '-X', 'POST', '-D', '-', '-o', '/dev/null', '-H', 'Early-Data: 1', 'http://127.0.0.1:8000/_test/delivery/zero-rtt']);
        $this->assertSame(0, $code425);
        $this->assertStringContainsString('425', $headers425);

        // 4) Client early abort on long NDJSON stream leaves Octane worker healthy
        $proc = proc_open(
            ['curl', '-sS', '-N', '--http1.1', 'http://127.0.0.1:8000/_test/delivery/ndjson?count=200&delay_ms=30'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $firstLine = fgets($pipes[1]);
        $this->assertIsString($firstLine);
        $this->assertStringContainsString('"seq":1', $firstLine);

        // Terminate client early
        proc_terminate($proc);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        [$healthCode, $healthBody] = $this->runCurl(['-sS', 'http://127.0.0.1:8000/_health/live']);
        $this->assertSame(0, $healthCode);
        $this->assertStringContainsString('"status":"ok"', $healthBody);
    }

    /**
     * @param  list<string>  $args
     * @return array{int, string}
     */
    private function runCurl(array $args): array
    {
        $proc = proc_open(
            array_merge(['curl'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $this->assertIsString($out, $err !== false ? $err : '');

        return [$code, $out];
    }
}
