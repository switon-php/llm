<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Eventing\ListenerProviderInterface;
use Switon\Llm\Event\HttpFailed;
use Switon\Llm\Event\HttpRequested;
use Switon\Llm\Event\HttpRequesting;
use Switon\Llm\Event\HttpStreaming;
use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Exception\HttpTransportException;
use Switon\Llm\Http\Client;
use Switon\Llm\Tests\TestCase;
use Switon\Testing\EventDispatcher as TestEventDispatcher;
use Swoole\Coroutine;
use Swoole\Runtime;

#[CoversClass(Client::class)]
class HttpClientTest extends TestCase
{
    /** @var list<resource> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $this->servers = [];

        parent::tearDown();
    }
    public function testPostDispatchesHttpLifecycleEvents(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Request-Id: req-123\r\nConnection: close\r\n\r\n{\"ok\":true}",
        );
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        $response = $httpClient->post($url, ['Authorization' => 'Bearer x'], '{}');

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('{"ok":true}', $response->body);
        $this->assertSame('application/json', $response->headers['content-type']);
        $this->assertSame('req-123', $response->headers['x-request-id']);

        $requesting = $dispatcher->getEventsByClass(HttpRequesting::class);
        $this->assertCount(1, $requesting);
        $this->assertSame($url, $requesting[0]->request->url);
        $this->assertFalse($requesting[0]->request->stream);

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('{"ok":true}', $requested[0]->response->body);
        $this->assertSame('req-123', $requested[0]->response->headers['x-request-id']);
    }

    public function testPostHttpRequestingMutationIsObserved(): void
    {
        $url = $this->httpUrl("HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nok");
        $dispatcher = $this->eventDispatcher();
        $httpClient = $this->make(Client::class);

        $this->container->get(ListenerProviderInterface::class)->on(
            null,
            static function (HttpRequesting $event) use ($url): void {
                $event->request->url = $url;
                $event->request->headers['Authorization'] = 'Bearer mutated';
            },
        );

        $httpClient->post('http://127.0.0.1:1/', ['Authorization' => 'Bearer original'], '{}');

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertSame($url, $requested[0]->request->url);
        $this->assertSame('Bearer mutated', $requested[0]->request->headers['Authorization']);
    }

    public function testPostDispatchesHttpFailedOnErrorStatus(): void
    {
        $url = $this->httpUrl("HTTP/1.1 502 Bad Gateway\r\nConnection: close\r\n\r\nbad gateway");
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post($url, [], '{}');
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(502, $e->getStatusCode());
            $this->assertSame('bad gateway', $e->getResponseBody());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertSame(502, $failed[0]->response?->statusCode);
        $this->assertSame('bad gateway', $failed[0]->response?->body);
        $this->assertCount(0, $dispatcher->getEventsByClass(HttpRequested::class));
    }

    public function testPostDispatchesHttpFailedOnNon2xxRedirect(): void
    {
        $url = $this->httpUrl("HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1/next\r\nConnection: close\r\n\r\n");
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post($url, [], '{}');
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(302, $e->getStatusCode());
        }

        $this->assertCount(1, $dispatcher->getEventsByClass(HttpFailed::class));
        $this->assertCount(0, $dispatcher->getEventsByClass(HttpRequested::class));
    }

    public function testKeepAliveReusesOneConnection(): void
    {
        $url = $this->keepAliveUrl(2);
        $httpClient = $this->make(Client::class);

        $first = $httpClient->post($url, ['Content-Type' => 'application/json'], '{"n":1}');
        $second = $httpClient->post($url, ['Content-Type' => 'application/json'], '{"n":2}');

        $this->assertSame('one', $first->body);
        $this->assertSame('two', $second->body);
    }

    public function testCloneDoesNotTakeTheParentSocket(): void
    {
        $url = $this->keepAliveUrl(2);
        $httpClient = $this->make(Client::class);
        $this->assertSame('one', $httpClient->post($url, [], '{}')->body);
        $copy = clone $httpClient;
        $this->assertSame('two', $httpClient->post($url, [], '{}')->body);
        unset($copy);
    }

    public function testBytesPastTheFrameDropTheSocket(): void
    {
        [$url, $marker] = $this->overflowUrl();
        $httpClient = $this->make(Client::class);

        $first = $httpClient->post($url, [], '{}');
        $second = $httpClient->post($url, [], '{}');

        $this->assertSame('one', $first->body);
        $this->assertSame('two', $second->body);
        $this->assertSame('closed', trim((string) file_get_contents($marker)));
    }

    public function testReusedSocketClosedBeforeHeadersOpensOnceMore(): void
    {
        $url = $this->staleReuseUrl();
        $httpClient = $this->make(Client::class);

        $this->assertSame('one', $httpClient->post($url, [], '{}')->body);
        $this->assertSame('two', $httpClient->post($url, [], '{}')->body);
    }

    public function testWriteIdleTimeoutAbortsWhenThePeerStopsReading(): void
    {
        $url = $this->stallUrl();
        $httpClient = $this->make(Client::class);
        $started = microtime(true);

        try {
            $httpClient->post($url, [], str_repeat('x', 512 * 1024), 1);
            $this->fail('Expected HttpTransportException on a stalled write.');
        } catch (HttpTransportException $e) {
            $this->assertSame('LLM HTTP stream idle timeout.', $e->getMessage());
        }

        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    public function testPostSendsAnAbsoluteUriThroughAnHttpProxy(): void
    {
        $origin = $this->httpUrl("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\nproxied");
        [$proxy, $log] = $this->proxyUrl();
        $httpClient = $this->make(Client::class, ['proxy' => $proxy]);

        $response = $httpClient->post($origin, ['Content-Type' => 'application/json'], '{}', 60);

        $this->assertSame('proxied', $response->body);
        $this->assertStringContainsString('POST http://127.0.0.1:', (string) file_get_contents($log));
    }

    public function testStreamOpensAConnectTunnelForAnHttpsTarget(): void
    {
        [$proxy, $log] = $this->proxyUrl();
        $httpClient = $this->make(Client::class, ['proxy' => $proxy]);

        try {
            $httpClient->stream('https://example.test/v1/messages', [], '{}', 5, static function (string $line): void {
            });
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException) {
        }

        $log = (string) file_get_contents($log);
        $this->assertStringContainsString('CONNECT example.test:443 HTTP/1.1', $log);
    }

    public function testPostDispatchesHttpFailedWhenTheConnectionFails(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post('http://127.0.0.1:1/', [], '{}', 1);
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $failed[0]->error->getMessage());
    }

    public function testPostDispatchesHttpFailedWhenTheHostRefuses(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->post('http://127.0.0.1:1/', [], '{}', 1);
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $failed[0]->error->getMessage());
    }

    public function testStreamDispatchesHttpStreamingAndRequested(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nX-Request-Id: stream-1\r\nConnection: close\r\n\r\ndata: hello\ndata: [DONE]\n",
        );
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();
        $lines = [];

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['data: hello', 'data: [DONE]'], $lines);

        $streaming = $dispatcher->getEventsByClass(HttpStreaming::class);
        $this->assertCount(2, $streaming);
        $this->assertSame('data: hello', $streaming[0]->line);

        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertTrue($requested[0]->request->stream);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('', $requested[0]->response->body);
        $this->assertSame('text/event-stream', $requested[0]->response->headers['content-type']);
        $this->assertSame('stream-1', $requested[0]->response->headers['x-request-id']);
    }

    public function testStreamIdleTimeoutAbortsWhenNoBytesArrive(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\n",
            3,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];

        try {
            $httpClient->stream($url, [], '{}', 1, static function (string $line) use (&$lines): void {
                $lines[] = $line;
            });
            $this->fail('Expected HttpTransportException on idle stall.');
        } catch (HttpTransportException) {
        }

        $this->assertSame(['data: one'], $lines);
        $this->assertCount(1, $this->eventDispatcher()->getEventsByClass(HttpFailed::class));
    }

    public function testStreamKeepsBytesThatArriveOnATimedOutRead(): void
    {
        $this->requireSwooleHooks();
        $url = $this->dripUrl(["data: one\n", "data: two\n", "data: three\n"]);
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines): void {
                $httpClient->stream($url, ['Content-Type' => 'application/json'], '{}', 5, static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                });
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertSame(['data: one', 'data: two', 'data: three'], $lines);
    }

    public function testStreamKeepsGoingWhenBytesArriveSlowlyWithinIdleWindow(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: [DONE]\n",
        );
        $httpClient = $this->make(Client::class);
        $lines = [];

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['data: one', 'data: two', 'data: [DONE]'], $lines);
    }

    public function testStreamDispatchesHttpFailedWhenTheHostRefuses(): void
    {
        $httpClient = $this->make(Client::class);
        $dispatcher = $this->eventDispatcher();

        try {
            $httpClient->stream('http://127.0.0.1:1/', [], '{}', 1, static function (string $line): void {
            });
            $this->fail('Expected HttpTransportException.');
        } catch (HttpTransportException $e) {
            $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $e->getMessage());
        }

        $failed = $dispatcher->getEventsByClass(HttpFailed::class);
        $this->assertCount(1, $failed);
        $this->assertNull($failed[0]->response);
        $this->assertMatchesRegularExpression('/^LLM HTTP stream failed to open \(.+\)\.$/', $failed[0]->error->getMessage());
    }

    public function testStreamAbortWhileWaitingForHeaders(): void
    {
        $this->requireSwooleHooks();
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: late\n",
            delay: 2,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);
        $elapsed = 0.0;

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines, &$elapsed): void {
                $abort = false;
                Coroutine::create(static function () use (&$abort): void {
                    usleep(50000);
                    $abort = true;
                });
                $started = microtime(true);
                $httpClient->stream(
                    $url,
                    ['Content-Type' => 'application/json'],
                    '{}',
                    30,
                    static function (string $line) use (&$lines): void {
                        $lines[] = $line;
                    },
                    shouldAbort: static function () use (&$abort): bool {
                        return $abort;
                    },
                );
                $elapsed = microtime(true) - $started;
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertLessThan(0.5, $elapsed);
        $this->assertSame([], $lines);
    }

    public function testStreamAbortWhileBodyIsQuiet(): void
    {
        $this->requireSwooleHooks();
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n",
            hang: 2,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);
        $started = microtime(true);

        try {
            Coroutine\run(static function () use ($httpClient, $url, &$lines): void {
                $httpClient->stream(
                    $url,
                    ['Content-Type' => 'application/json'],
                    '{}',
                    30,
                    static function (string $line) use (&$lines): void {
                        $lines[] = $line;
                    },
                    shouldAbort: static fn (): bool => true,
                );
            });
        } finally {
            Runtime::setHookFlags($flags);
        }

        $this->assertLessThan(0.5, microtime(true) - $started);
        $this->assertSame([], $lines);
    }

    public function testStreamShouldAbortStopsEarly(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: three\n",
            3,
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $stop = false;

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines, &$stop): void {
            $lines[] = $line;
            $stop = true;
        }, shouldAbort: static function () use (&$stop): bool {
            return $stop;
        });

        $this->assertSame(['data: one'], $lines);

        $dispatcher = $this->eventDispatcher();
        $requested = $dispatcher->getEventsByClass(HttpRequested::class);
        $this->assertCount(1, $requested);
        $this->assertSame(200, $requested[0]->response->statusCode);
        $this->assertSame('', $requested[0]->response->body);
    }

    public function testFinishedAnswerSurvivesASilentUsageTail(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"OK\"},\"finish_reason\":\"stop\"}]}\n\n",
            hang: 2,
        );
        $llm = $this->make(\Switon\Llm\OpenAi::class, [
            'baseUrl' => dirname(dirname($url)),
            'model' => 'local',
            'timeout' => 1,
        ]);
        $step = \Switon\Ai\Completion::of(\Switon\Ai\Message\UserMessage::of('Hi'));
        $thread = $this->hang(new \Switon\Ai\Thread('demo'), $step);
        $start = microtime(true);
        $llm->stream($thread, \Switon\Ai\Charter::of());

        self::assertLessThan(1.0, microtime(true) - $start);
        self::assertSame('OK', $step->output?->text());
        self::assertSame('stop', $step->finishReason);
        self::assertNull($step->usage);
    }

    public function testStreamFinishReasonStopsEarly(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\ndata: one\ndata: two\ndata: three\n",
        );
        $httpClient = $this->make(Client::class);
        $lines = [];
        $finishReason = null;

        $httpClient->stream($url, [], '{}', 60, static function (string $line) use (&$lines, &$finishReason): void {
            $lines[] = $line;
            if ($line === 'data: one') {
                $finishReason = 'stop';
            }
        }, $finishReason);

        $this->assertSame(['data: one'], $lines);
    }

    public function testStreamHttpFailedIncludesProviderErrorDetail(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
            . '{"type":"error","error":{"type":"invalid_request_error","message":"tool call result does not follow tool call (2013)"}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString('tool call result does not follow tool call', $e->getResponseBody());
        }
    }

    public function testStreamHttpFailedIncludesSseFramedProviderErrorDetail(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 400 Bad Request\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n"
            . 'data: {"type":"error","error":{"type":"invalid_request_error","message":"sse framed provider error"}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString('sse framed provider error', $e->getResponseBody());
        }
    }

    public function testStreamHttpFailedIncludesOpenAiStyleErrorWithoutTypeField(): void
    {
        $url = $this->httpUrl(
            "HTTP/1.1 404 Not Found\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n"
            . '{"error":{"message":"model \'qwen2.5-coder:7b\' not found","type":"not_found_error","param":null,"code":null}}' . "\n",
        );
        $httpClient = $this->make(Client::class);

        try {
            $httpClient->stream($url, [], '{}', 60, static function (string $line): void {
            });
            $this->fail('Expected HttpStatusException.');
        } catch (HttpStatusException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertStringContainsString("model 'qwen2.5-coder:7b' not found", $e->getResponseBody());
            $this->assertStringContainsString("model 'qwen2.5-coder:7b' not found", $e->interruptMessage());
        }
    }

    /**
     * Timed reads and abort use Swoole's hooked stream functions.
     */
    private function requireSwooleHooks(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to hook stream reads.');
        }
    }

    private function httpUrl(string $raw, int $hang = 0, int $delay = 0): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $bodyFile = $dir . '/body';
        file_put_contents($bodyFile, $raw);
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$conn = stream_socket_accept($listen, 5);
$buf = '';
while ($conn && !str_contains($buf, "\r\n\r\n")) {
    $piece = fread($conn, 8192);
    if ($piece === false || $piece === '') {
        break;
    }
    $buf .= $piece;
}
if ((int) ($argv[4] ?? 0) > 0) {
    sleep((int) $argv[4]);
}
fwrite($conn, (string) file_get_contents($argv[2]));
if ((int) $argv[3] > 0) {
    sleep((int) $argv[3]);
}
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, $bodyFile, (string) $hang, (string) $delay],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions';
    }

    private function keepAliveUrl(int $replies): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$conn = stream_socket_accept($listen, 5);
$bodies = ['one', 'two', 'three'];
for ($i = 0; $i < (int) $argv[2]; $i++) {
    $buf = '';
    while ($conn && !str_contains($buf, "\r\n\r\n")) {
        $piece = fread($conn, 8192);
        if ($piece === false || $piece === '') {
            break 2;
        }
        $buf .= $piece;
    }
    if (preg_match('/Content-Length:\s*(\d+)/i', $buf, $m) === 1) {
        $need = (int) $m[1];
        $split = explode("\r\n\r\n", $buf, 2);
        $have = $split[1] ?? '';
        while (strlen($have) < $need) {
            $piece = fread($conn, $need - strlen($have));
            if ($piece === false || $piece === '') {
                break 2;
            }
            $have .= $piece;
        }
    }
    $body = $bodies[$i] ?? 'ok';
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body);
}
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, (string) $replies],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions';
    }

    /**
     * First response is `one` plus bytes past Content-Length. A second accept answers `two`.
     * The marker file records whether the client wrote another request on the first socket.
     *
     * @return array{0: string, 1: string} URL and marker path.
     */
    private function overflowUrl(): array
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $marker = $dir . '/marker';
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$readRequest = static function ($conn): bool {
    $buf = '';
    while ($conn && !str_contains($buf, "\r\n\r\n")) {
        $piece = fread($conn, 8192);
        if ($piece === false || $piece === '') {
            return false;
        }
        $buf .= $piece;
    }
    if (preg_match('/Content-Length:\s*(\d+)/i', $buf, $m) === 1) {
        $need = (int) $m[1];
        $split = explode("\r\n\r\n", $buf, 2);
        $have = $split[1] ?? '';
        while (strlen($have) < $need) {
            $piece = fread($conn, $need - strlen($have));
            if ($piece === false || $piece === '') {
                return false;
            }
            $have .= $piece;
        }
    }

    return true;
};
$conn = stream_socket_accept($listen, 5);
if ($conn === false || !$readRequest($conn)) {
    exit(1);
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: keep-alive\r\n\r\noneJUNK");
stream_set_timeout($conn, 2);
$more = fread($conn, 128);
file_put_contents($argv[2], is_string($more) && $more !== '' ? 'reused' : 'closed');
fclose($conn);
$conn = stream_socket_accept($listen, 5);
if ($conn === false || !$readRequest($conn)) {
    exit(1);
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\ntwo");
fclose($conn);
PHP);
        $this->startServer($script, [$addrFile, $marker]);

        return ['http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions', $marker];
    }

    /** First reply stays open, the next request on that socket is dropped, the retry is `two`. */
    private function staleReuseUrl(): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$readRequest = static function ($conn): bool {
    $buf = '';
    while ($conn && !str_contains($buf, "\r\n\r\n")) {
        $piece = fread($conn, 8192);
        if ($piece === false || $piece === '') {
            return false;
        }
        $buf .= $piece;
    }
    if (preg_match('/Content-Length:\s*(\d+)/i', $buf, $m) === 1) {
        $need = (int) $m[1];
        $split = explode("\r\n\r\n", $buf, 2);
        $have = $split[1] ?? '';
        while (strlen($have) < $need) {
            $piece = fread($conn, $need - strlen($have));
            if ($piece === false || $piece === '') {
                return false;
            }
            $have .= $piece;
        }
    }

    return true;
};
$conn = stream_socket_accept($listen, 5);
if ($conn === false || !$readRequest($conn)) {
    exit(1);
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: keep-alive\r\n\r\none");
if (!$readRequest($conn)) {
    exit(1);
}
fclose($conn);
$conn = stream_socket_accept($listen, 5);
if ($conn === false || !$readRequest($conn)) {
    exit(1);
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\ntwo");
fclose($conn);
PHP);
        $this->startServer($script, [$addrFile]);

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions';
    }

    /** Accepts a connection and does not read it. */
    private function stallUrl(): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$conn = stream_socket_accept($listen, 5);
if ($conn !== false && function_exists('socket_import_stream')) {
    $sock = socket_import_stream($conn);
    if ($sock !== false) {
        socket_set_option($sock, SOL_SOCKET, SO_RCVBUF, 1024);
    }
}
sleep(5);
PHP);
        $this->startServer($script, [$addrFile]);

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/chat/completions';
    }

    /** @param list<string> $args */
    private function startServer(string $script, array $args): void
    {
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, ...$args],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $addrFile = $args[0];
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }
    }

    /**
     * A forward proxy: an absolute URI is forwarded to its origin, a CONNECT is
     * accepted and then closed after the first tunnel bytes.
     *
     * @return array{0: string, 1: string} Proxy URL and the log file it writes.
     */
    private function proxyUrl(): array
    {
        $dir = sys_get_temp_dir() . '/swit-llm-proxy-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $logFile = $dir . '/log';
        $script = $dir . '/proxy.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$conn = stream_socket_accept($listen, 10);
$head = '';
while ($conn && !str_contains($head, "\r\n\r\n")) {
    $piece = fread($conn, 8192);
    if ($piece === false || $piece === '') {
        break;
    }
    $head .= $piece;
}
$line = (string) strtok($head, "\r\n");
file_put_contents($argv[2], $line . "\n", FILE_APPEND);
$uri = explode(' ', $line)[1] ?? '';
if (!str_starts_with($uri, 'http://')) {
    fwrite($conn, "HTTP/1.1 200 Connection Established\r\n\r\n");
    $hello = fread($conn, 8192);
    file_put_contents($argv[2], 'tunnel-bytes=' . strlen((string) $hello) . "\n", FILE_APPEND);
    fclose($conn);
    exit(0);
}
$target = parse_url($uri);
$origin = stream_socket_client('tcp://' . $target['host'] . ':' . $target['port'], $errno, $error, 5);
$path = ($target['path'] ?? '/') . (isset($target['query']) ? '?' . $target['query'] : '');
fwrite($origin, 'POST ' . $path . " HTTP/1.1\r\n" . substr($head, strlen($line) + 2));
while (true) {
    $read = [$conn, $origin];
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 5) < 1) {
        break;
    }
    foreach ($read as $socket) {
        $chunk = fread($socket, 8192);
        if ($chunk === false || $chunk === '') {
            break 2;
        }
        fwrite($socket === $conn ? $origin : $conn, $chunk);
    }
}
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, $logFile],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP proxy did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return ['http://' . trim((string) file_get_contents($addrFile)), $logFile];
    }

    /**
     * @param list<string> $lines
     */
    private function dripUrl(array $lines): string
    {
        $dir = sys_get_temp_dir() . '/swit-llm-http-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $addrFile = $dir . '/addr';
        $bodyFile = $dir . '/body';
        file_put_contents($bodyFile, implode('', $lines));
        $script = $dir . '/serve.php';
        file_put_contents($script, <<<'PHP'
<?php
$listen = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1] . '.tmp', stream_socket_get_name($listen, false));
rename($argv[1] . '.tmp', $argv[1]);
$conn = stream_socket_accept($listen, 5);
$buf = '';
while ($conn && !str_contains($buf, "\r\n\r\n")) {
    $piece = fread($conn, 8192);
    if ($piece === false || $piece === '') {
        break;
    }
    $buf .= $piece;
}
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
foreach (explode("\n", (string) file_get_contents($argv[2])) as $line) {
    if ($line === '') {
        continue;
    }
    $piece = $line . "\n";
    fwrite($conn, dechex(strlen($piece)) . "\r\n" . $piece . "\r\n");
    usleep(250000);
}
fwrite($conn, "0\r\n\r\n");
fclose($conn);
PHP);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, $script, $addrFile, $bodyFile],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($server === false) {
            $this->fail('HTTP test server did not start.');
        }
        $this->servers[] = $server;
        $deadline = microtime(true) + 2;
        while (!is_file($addrFile) && microtime(true) < $deadline) {
            usleep(10000);
        }

        return 'http://' . trim((string) file_get_contents($addrFile)) . '/v1/messages';
    }

    protected function eventDispatcher(): TestEventDispatcher
    {
        $dispatcher = $this->container->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(TestEventDispatcher::class, $dispatcher);

        return $dispatcher;
    }
}
