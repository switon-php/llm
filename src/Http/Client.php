<?php

declare(strict_types=1);

namespace Switon\Llm\Http;

use Psr\EventDispatcher\EventDispatcherInterface;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ClockInterface;
use Switon\Llm\Event\HttpFailed;
use Switon\Llm\Event\HttpRequested;
use Switon\Llm\Event\HttpRequesting;
use Switon\Llm\Event\HttpStreaming;
use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Exception\HttpTransportException;
use Switon\Sync\CancellableCall;
use Throwable;

use function base64_encode;
use function error_clear_last;
use function error_get_last;
use function explode;
use function feof;
use function fclose;
use function fread;
use function fwrite;
use function getenv;
use function hexdec;
use function implode;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function ltrim;
use function max;
use function min;
use function parse_url;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_select;
use function stream_set_timeout;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Socket-backed HTTP client for LLM requests (JSON and SSE).
 *
 * The client keeps one socket for the next request while the peer keeps it. A
 * reused socket is checked for a peer close first, and one idle longer than
 * {@see self::REUSE_IDLE_SECONDS} is dropped instead of reused.
 * {@see self::__clone()} drops the socket, so a copy opens its own and the parent
 * keeps its own.
 *
 * This class frames the response itself, because a kept socket must be left at an
 * exact message boundary: `Content-Length`, `Transfer-Encoding: chunked`, or
 * close-delimited. Only the first two leave the socket reusable, and only when
 * the read stopped on that boundary. Bytes past the frame, a close-delimited
 * body, or EOF drop the socket.
 *
 * Every read and write waits at most {@see self::WATCH_MS} milliseconds, so cancel
 * and the idle cap are checked about every tick. The connect runs through
 * {@see CancellableCall::invoke()} so a handshake cannot hold the caller.
 * A reused socket that closes before the status line is opened once more.
 *
 * A `proxy` on this client is used as written. When it is empty, `HTTPS_PROXY` /
 * `HTTP_PROXY` apply unless `NO_PROXY` matches or the target is loopback. An
 * `https` target goes through `CONNECT` and then a TLS handshake over that tunnel;
 * an `http` target is sent to the proxy as an absolute URI.
 *
 * cURL is not used on purpose: under `SWOOLE_HOOK_ALL` (which the CLI enables at
 * boot) PHP's curl functions are replaced by Swoole's shim, which blocks in
 * `curl_multi_add_handle()` and rejects `CURLOPT_LOW_SPEED_*`, so neither a
 * cancellable poll loop nor an idle cap can be expressed there.
 *
 * @see \Switon\Llm\Http\ClientInterface
 */
class Client implements ClientInterface
{
    /**
     * Connect phase only: name lookup plus TCP/TLS. Generous on purpose — a
     * measured handshake to a distant provider takes 0.4–2.0 seconds here, and a
     * tight budget turns a slow link into a hard failure. The connect is
     * cancellable, so the wait is never uninterruptible.
     */
    protected const int CONNECT_TIMEOUT_MS = 10000;

    /** Read and write wait, so cancel and the idle cap land within one tick. */
    protected const int WATCH_MS = 10;

    /** One socket read. Streaming delivers lines as they arrive. */
    protected const int READ_BYTES = 8192;

    /** A socket idle for longer than this is not offered to the peer again. */
    protected const float REUSE_IDLE_SECONDS = 30.0;

    #[Autowired] protected EventDispatcherInterface $eventDispatcher;
    #[Autowired] protected ClockInterface $clock;

    /**
     * Proxy URL for this connection; empty falls back to the environment.
     * Supplied by the container when the client is created, so a clone keeps it.
     */
    #[Autowired] protected ?string $proxy = null;

    /** @var null|resource Socket kept for the next request. */
    protected $socket = null;

    /** Key of the kept socket: the peer plus, behind a proxy, the tunnel target. */
    protected string $socketKey = '';

    protected float $socketUsedAt = 0.0;

    public function __clone(): void
    {
        $this->socket = null;
        $this->socketKey = '';
        $this->socketUsedAt = 0.0;
    }

    public function __destruct()
    {
        $this->closeSocket();
    }

    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, array $headers, string $body, int $timeout = 60): Response
    {
        $started = $this->clock->microtime();
        $request = new Request($url, $headers, $body, $timeout, stream: false);
        $this->eventDispatcher->dispatch(new HttpRequesting($this, $request));

        $responseBody = '';
        try {
            [$statusCode, $responseHeaders] = $this->transfer(
                $request,
                static function (string $bytes) use (&$responseBody): bool {
                    $responseBody .= $bytes;

                    return true;
                },
            );
        } catch (Throwable $e) {
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $e,
                $this->clock->elapsed($started),
            ));

            throw $e;
        }

        $elapsed = $this->clock->elapsed($started);
        $response = new Response($statusCode, $responseBody, $responseHeaders);

        if ($statusCode < 200 || $statusCode >= 300) {
            $error = HttpStatusException::of(
                'LLM HTTP request failed ({status_code}).',
                ['status_code' => $statusCode, 'body' => $response->body,],
            );
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $error,
                $elapsed,
                $response,
            ));

            throw $error;
        }

        $this->eventDispatcher->dispatch(new HttpRequested(
            $this,
            $request,
            $response,
            $elapsed,
        ));

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    public function stream(
        string $url,
        array $headers,
        string $body,
        int $timeout,
        callable $onLine,
        ?string &$finishReason = null,
        ?callable $shouldAbort = null,
    ): void {
        $started = $this->clock->microtime();
        $request = new Request($url, $headers, $body, $timeout, stream: true);
        $this->eventDispatcher->dispatch(new HttpRequesting($this, $request));

        $buffer = '';
        $responseHeaders = [];
        /** @var list<string> $streamLines */
        $streamLines = [];

        $onBytes = function (string $bytes) use ($request, &$buffer, &$streamLines, $onLine, &$finishReason, $shouldAbort): bool {
            $buffer .= $bytes;
            while (($position = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $position), "\r");
                $buffer = substr($buffer, $position + 1);
                $streamLines[] = $line;
                $this->eventDispatcher->dispatch(new HttpStreaming($this, $request, $line));
                $onLine($line);
                if ($this->shouldStopStream($finishReason, $shouldAbort)) {
                    return false;
                }
            }

            return true;
        };

        try {
            [$statusCode, $responseHeaders, $stopped] = $this->transfer($request, $onBytes, $shouldAbort);
        } catch (Throwable $e) {
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $e,
                $this->clock->elapsed($started),
            ));

            throw $e;
        }

        if ($stopped) {
            $elapsed = $this->clock->elapsed($started);
            $response = new Response(200, '', $responseHeaders);
            $this->eventDispatcher->dispatch(new HttpRequested(
                $this,
                $request,
                $response,
                $elapsed,
            ));

            return;
        }

        if ($buffer !== '') {
            $line = rtrim($buffer, "\r");
            $streamLines[] = $line;
            $this->eventDispatcher->dispatch(new HttpStreaming($this, $request, $line));
            $onLine($line);
        }

        $elapsed = $this->clock->elapsed($started);
        $errorBody = $this->extractStreamErrorDetail($streamLines);
        if ($errorBody === '' && $buffer !== '') {
            $errorBody = trim($buffer);
        }
        $response = new Response($statusCode, $errorBody, $responseHeaders);

        if ($statusCode < 200 || $statusCode >= 300) {
            $error = HttpStatusException::of('LLM HTTP streaming request failed.', [
                'status_code' => $statusCode,
                'body' => $errorBody,
            ]);
            $this->eventDispatcher->dispatch(new HttpFailed(
                $this,
                $request,
                $error,
                $elapsed,
                $response,
            ));

            throw $error;
        }

        $this->eventDispatcher->dispatch(new HttpRequested(
            $this,
            $request,
            $response,
            $elapsed,
        ));
    }

    /**
     * @phpstan-impure Finish reason / abort state can change between calls (by-ref + callback).
     */
    protected function shouldStopStream(?string $finishReason, ?callable $shouldAbort): bool
    {
        // Empty string is "not finished" (some OpenAI-compat relays); only real reasons abort.
        if ($finishReason !== null && $finishReason !== '') {
            return true;
        }

        return $shouldAbort !== null && $shouldAbort();
    }

    /**
     * Sends one request and reads its response on a kept or fresh socket.
     *
     * The socket is dropped on any abort or transport failure: a half-read
     * response would corrupt the next one. A finished response leaves it in place
     * for the next call when the framing reached the end with nothing left over
     * and the peer did not ask for close. A reused socket that closes before the
     * status line is dropped and the request is sent once more on a new socket.
     *
     * @param callable(string): bool $onBytes Return false to stop the transfer.
     * @param null|callable(): bool $shouldAbort
     *
     * @return array{0: int, 1: array<string, string>, 2: bool} Status, headers, and whether the caller stopped it.
     */
    protected function transfer(Request $request, callable $onBytes, ?callable $shouldAbort = null): array
    {
        $target = $this->target($request);
        $proxy = $this->proxyFor($this->proxy, $target['host']);

        $allowRetry = true;
        while (true) {
            $opened = $this->socketFor($request, $target, $proxy, $shouldAbort);
            if ($opened === null) {
                return [0, [], true];
            }
            [$socket, $reused] = $opened;

            try {
                if (!$this->writeAll($socket, $this->wire($request, $target, $proxy), $request, $shouldAbort)) {
                    $this->closeSocket();

                    return [0, [], true];
                }

                $head = $this->readHead($socket, $request, $shouldAbort);
                if ($head === null) {
                    $this->closeSocket();

                    return [0, [], true];
                }
                [$statusCode, $headers, $leftover] = $head;

                $stopped = false;
                $complete = $this->readBody($socket, $request, $headers, $leftover, $onBytes, $shouldAbort, $stopped);
            } catch (HttpTransportException $e) {
                $this->closeSocket();
                if ($allowRetry && $reused && $this->staleReuse($e)) {
                    $allowRetry = false;
                    continue;
                }

                throw $e;
            } catch (Throwable $e) {
                $this->closeSocket();

                throw $e;
            }

            $close = $stopped
                || !$complete
                || $statusCode < 100
                || strtolower($headers['connection'] ?? '') === 'close';
            if ($close) {
                $this->closeSocket();
            } else {
                $this->socketUsedAt = $this->clock->microtime();
            }

            return [$statusCode, $headers, $stopped];
        }
    }

    /** Retry a stale pooled socket once, only before any response bytes arrive. */
    protected function staleReuse(HttpTransportException $e): bool
    {
        $error = $e->getContext()['error'] ?? '';

        return $error === 'write closed' || $error === 'closed before headers';
    }

    /**
     * @return array{scheme: string, host: string, port: int, path: string, secure: bool}
     */
    protected function target(Request $request): array
    {
        $parts = parse_url($request->url);
        $scheme = is_array($parts) ? (string) ($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'invalid url']);
        }

        $secure = $scheme === 'https';
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $parts['port'] ?? ($secure ? 443 : 80),
            'path' => $path,
            'secure' => $secure,
        ];
    }

    /**
     * The proxy for this request: the configured URL wins, then the environment.
     *
     * @return null|array{host: string, port: int, auth: string} Null means a direct connection.
     */
    protected function proxyFor(?string $configured, string $host): ?array
    {
        $url = is_string($configured) ? trim($configured) : '';
        if ($url === '') {
            // An environment proxy never captures a loopback target: nobody proxies 127.0.0.1,
            // and a stray HTTPS_PROXY must not break a local endpoint or the test fixtures.
            if ($this->bypassed($host) || $this->loopback($host)) {
                return null;
            }
            $url = (string) (getenv('HTTPS_PROXY') ?: getenv('https_proxy') ?: getenv('HTTP_PROXY') ?: getenv('http_proxy') ?: '');
            $url = trim($url);
        }
        if ($url === '') {
            return null;
        }

        $parts = parse_url(str_contains($url, '://') ? $url : 'http://' . $url);
        if (!is_array($parts)) {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'invalid proxy ' . $url]);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        if ($scheme !== 'http') {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', [
                'error' => 'unsupported proxy scheme ' . $scheme,
            ]);
        }
        $proxyHost = (string) ($parts['host'] ?? '');
        if ($proxyHost === '') {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'invalid proxy ' . $url]);
        }
        $auth = '';
        if (isset($parts['user'])) {
            $auth = base64_encode((string) $parts['user'] . ':' . (string) ($parts['pass'] ?? ''));
        }

        return [
            'host' => $proxyHost,
            'port' => isset($parts['port']) ? (int) $parts['port'] : 80,
            'auth' => $auth,
        ];
    }

    protected function loopback(string $host): bool
    {
        $host = strtolower($host);

        return $host === 'localhost' || $host === '::1' || $host === '[::1]' || str_starts_with($host, '127.');
    }

    /** `NO_PROXY` / `no_proxy`: exact host, `.suffix`, or `*`. */
    protected function bypassed(string $host): bool
    {
        $raw = (string) (getenv('NO_PROXY') ?: getenv('no_proxy') ?: '');
        if ($raw === '') {
            return false;
        }

        $host = strtolower($host);
        foreach (explode(',', $raw) as $entry) {
            $entry = strtolower(trim($entry));
            if ($entry === '') {
                continue;
            }
            if ($entry === '*') {
                return true;
            }
            if (str_contains($entry, ':')) {
                $entry = substr($entry, 0, (int) strrpos($entry, ':'));
            }
            $entry = ltrim($entry, '.');
            if ($entry !== '' && ($host === $entry || str_ends_with($host, '.' . $entry))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The kept socket when it matches this request and still looks open, or a new
     * one. Returns null when the caller stopped the connect.
     *
     * @param array{scheme: string, host: string, port: int, path: string, secure: bool} $target
     * @param null|array{host: string, port: int, auth: string} $proxy
     * @param null|callable(): bool $shouldAbort
     *
     * @return null|array{0: resource, 1: bool} The socket and whether it was already open, or null when cancelled.
     */
    protected function socketFor(Request $request, array $target, ?array $proxy, ?callable $shouldAbort): ?array
    {
        $authority = $target['host'] . ':' . $target['port'];
        $peer = $proxy === null
            ? ($target['secure'] ? 'tls' : 'tcp') . '://' . $authority
            : 'tcp://' . $proxy['host'] . ':' . $proxy['port'];
        // Behind a proxy the target is part of the key: one tunnel serves one authority.
        $key = $proxy === null ? $peer : $peer . '>' . $authority;

        if ($this->socket !== null) {
            if ($this->socketKey === $key
                && $this->clock->microtime() - $this->socketUsedAt <= self::REUSE_IDLE_SECONDS
                && $this->stillOpen($this->socket)) {
                return [$this->socket, true];
            }

            $this->closeSocket();
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
                // A tunnel connects to the proxy, so the certificate to verify is the target's.
                'peer_name' => $target['host'],
            ],
        ]);
        $timeout = self::CONNECT_TIMEOUT_MS / 1000;
        $socket = CancellableCall::invoke(function (CancellableCall $call) use ($peer, $timeout, $context) {
            error_clear_last();
            $opened = @stream_socket_client($peer, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
            if ($call->cancelled) {
                if (is_resource($opened)) {
                    fclose($opened);
                }

                return null;
            }
            if ($opened === false) {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', [
                    'error' => $error !== '' ? $error : (error_get_last()['message'] ?? ''),
                ]);
            }

            return $opened;
        }, $shouldAbort);

        if (!is_resource($socket)) {
            return null;
        }

        stream_set_timeout($socket, 0, self::WATCH_MS * 1000);

        if ($proxy !== null && $target['secure']) {
            if (!$this->tunnel($socket, $authority, $proxy, $shouldAbort)) {
                fclose($socket);

                return null;
            }
            if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                fclose($socket);
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'tls handshake through proxy']);
            }
            stream_set_timeout($socket, 0, self::WATCH_MS * 1000);
        }

        $this->socket = $socket;
        $this->socketKey = $key;

        return [$socket, false];
    }

    /**
     * Opens a `CONNECT` tunnel to the target authority on a proxy connection.
     *
     * @param resource $socket
     * @param array{host: string, port: int, auth: string} $proxy
     * @param null|callable(): bool $shouldAbort
     *
     * @return bool False when the caller stopped it.
     */
    protected function tunnel($socket, string $authority, array $proxy, ?callable $shouldAbort): bool
    {
        $lines = ['CONNECT ' . $authority . ' HTTP/1.1', 'Host: ' . $authority];
        if ($proxy['auth'] !== '') {
            $lines[] = 'Proxy-Authorization: Basic ' . $proxy['auth'];
        }
        $head = implode("\r\n", $lines) . "\r\n\r\n";

        $offset = 0;
        $length = strlen($head);
        $deadline = $this->clock->microtime() + self::CONNECT_TIMEOUT_MS / 1000;
        while ($offset < $length) {
            $written = @fwrite($socket, substr($head, $offset));
            if (is_int($written) && $written > 0) {
                $offset += $written;
                continue;
            }
            if ($shouldAbort !== null && $shouldAbort()) {
                return false;
            }
            if (feof($socket)) {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy closed the tunnel']);
            }
            if ($this->clock->microtime() > $deadline) {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy tunnel timeout']);
            }
        }

        $buffer = '';
        while (($end = strpos($buffer, "\r\n\r\n")) === false) {
            if ($shouldAbort !== null && $shouldAbort()) {
                return false;
            }
            if ($this->clock->microtime() > $deadline) {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy tunnel timeout']);
            }
            $read = fread($socket, self::READ_BYTES);
            if (is_string($read) && $read !== '') {
                $buffer .= $read;
                continue;
            }
            if (!$this->timedOut($socket)) {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy closed the tunnel']);
            }
        }

        [$status] = $this->parseHead(substr($buffer, 0, $end));
        if ($status < 200 || $status >= 300) {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy CONNECT ' . $status]);
        }
        // Bytes after the head would belong to the tunnel, and TLS speaks first: refuse rather than lose them.
        if (substr($buffer, $end + 4) !== '') {
            HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'proxy sent data after CONNECT']);
        }

        return true;
    }

    /**
     * A readable kept socket means the peer sent something we did not ask for
     * (usually a close), so it is not offered to the next request.
     *
     * @param resource $socket
     */
    protected function stillOpen($socket): bool
    {
        $read = [$socket];
        $write = null;
        $except = null;

        return @stream_select($read, $write, $except, 0) !== 1;
    }

    /**
     * @param array{scheme: string, host: string, port: int, path: string, secure: bool} $target
     * @param null|array{host: string, port: int, auth: string} $proxy
     */
    protected function wire(Request $request, array $target, ?array $proxy): string
    {
        // A proxy is addressed with the absolute URI for a plain http target; a tunnel needs origin form.
        $uri = $target['path'];
        if ($proxy !== null && !$target['secure']) {
            $default = 80;
            $uri = 'http://' . ($target['port'] === $default ? $target['host'] : $target['host'] . ':' . $target['port']) . $target['path'];
        }

        $seen = [];
        $lines = ['POST ' . $uri . ' HTTP/1.1'];
        foreach ($request->headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
            $seen[strtolower((string) $name)] = true;
        }
        if (!isset($seen['host'])) {
            $default = $target['secure'] ? 443 : 80;
            $lines[] = 'Host: ' . ($target['port'] === $default ? $target['host'] : $target['host'] . ':' . $target['port']);
        }
        if (!isset($seen['connection'])) {
            $lines[] = 'Connection: keep-alive';
        }
        if (!isset($seen['content-length'])) {
            $lines[] = 'Content-Length: ' . strlen($request->body);
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $request->body;
    }

    /**
     * @param resource $socket
     * @param null|callable(): bool $shouldAbort
     *
     * @return bool False when the caller stopped the write.
     */
    protected function writeAll($socket, string $bytes, Request $request, ?callable $shouldAbort): bool
    {
        $offset = 0;
        $length = strlen($bytes);
        $idleSeconds = (float) max(1, $request->timeout);
        $lastByteAt = $this->clock->microtime();
        while ($offset < $length) {
            $written = @fwrite($socket, substr($bytes, $offset, 65536));
            if (is_int($written) && $written > 0) {
                $offset += $written;
                $lastByteAt = $this->clock->microtime();
                continue;
            }
            if ($shouldAbort !== null && $shouldAbort()) {
                return false;
            }
            if (feof($socket)) {
                HttpTransportException::raise('LLM HTTP stream failed to open (write closed).', ['error' => 'write closed']);
            }
            if ($this->clock->microtime() - $lastByteAt > $idleSeconds) {
                HttpTransportException::raise('LLM HTTP stream idle timeout.');
            }
        }

        return true;
    }

    /**
     * @param resource $socket
     * @param null|callable(): bool $shouldAbort
     *
     * @return null|array{0: int, 1: array<string, string>, 2: string} Status, headers, and any body bytes read with the head.
     */
    protected function readHead($socket, Request $request, ?callable $shouldAbort): ?array
    {
        $buffer = '';
        $idleSeconds = (float) max(1, $request->timeout);
        $lastByteAt = $this->clock->microtime();

        while (true) {
            $end = strpos($buffer, "\r\n\r\n");
            if ($end !== false) {
                $leftover = substr($buffer, $end + 4);
                [$statusCode, $headers] = $this->parseHead(substr($buffer, 0, $end));
                // An interim 1xx head is followed by the real one.
                if ($statusCode >= 100 && $statusCode < 200) {
                    $buffer = $leftover;
                    continue;
                }

                return [$statusCode, $headers, $leftover];
            }

            if ($shouldAbort !== null && $shouldAbort()) {
                return null;
            }

            $read = fread($socket, self::READ_BYTES);
            if (is_string($read) && $read !== '') {
                $buffer .= $read;
                $lastByteAt = $this->clock->microtime();
                continue;
            }
            if ($this->timedOut($socket)) {
                if ($this->clock->microtime() - $lastByteAt > $idleSeconds) {
                    HttpTransportException::raise('LLM HTTP stream idle timeout.');
                }
                continue;
            }

            // A placeholder consumes its context key. Keep the retry reason available to staleReuse().
            HttpTransportException::raise('LLM HTTP stream failed to open (closed before headers).', [
                'error' => $buffer === '' ? 'closed before headers' : 'partial headers',
            ]);
        }
    }

    /**
     * Reads the body to its framing boundary, handing decoded bytes to the caller.
     *
     * @param resource $socket
     * @param array<string, string> $headers
     * @param callable(string): bool $onBytes
     * @param null|callable(): bool $shouldAbort
     *
     * @return bool Whether the socket is still on a message boundary (only then is it reusable).
     */
    protected function readBody(
        $socket,
        Request $request,
        array $headers,
        string $buffer,
        callable $onBytes,
        ?callable $shouldAbort,
        bool &$stopped,
    ): bool {
        $encoding = strtolower($headers['transfer-encoding'] ?? '');
        $length = isset($headers['content-length']) ? (int) $headers['content-length'] : null;
        $mode = str_contains($encoding, 'chunked') ? 'chunk-size' : ($length !== null ? 'length' : 'close');
        $remaining = $length ?? 0;
        $idleSeconds = (float) max(1, $request->timeout);
        $lastByteAt = $this->clock->microtime();
        $done = false;

        // An empty body arrives with no bytes to consume: 204, 304, HEAD-style replies.
        // Bytes already read past that frame belong to no request we sent.
        if ($mode === 'length' && $remaining === 0) {
            return $buffer === '';
        }

        while (true) {
            while ($buffer !== '' && !$done) {
                if ($mode === 'chunk-size') {
                    $position = strpos($buffer, "\r\n");
                    if ($position === false) {
                        break;
                    }
                    $line = substr($buffer, 0, $position);
                    $buffer = substr($buffer, $position + 2);
                    $size = (int) hexdec(trim(explode(';', $line, 2)[0]));
                    if ($size <= 0) {
                        $mode = 'trailer';
                        continue;
                    }
                    $remaining = $size;
                    $mode = 'chunk-data';
                    continue;
                }
                if ($mode === 'chunk-data' || $mode === 'length') {
                    $take = min($remaining, strlen($buffer));
                    if ($take > 0) {
                        if ($onBytes(substr($buffer, 0, $take)) === false) {
                            $stopped = true;

                            return false;
                        }
                        $buffer = substr($buffer, $take);
                        $remaining -= $take;
                    }
                    if ($remaining === 0) {
                        if ($mode === 'length') {
                            $done = true;
                        } else {
                            $mode = 'chunk-crlf';
                        }
                    }
                    continue;
                }
                if ($mode === 'chunk-crlf') {
                    $position = strpos($buffer, "\r\n");
                    if ($position === false) {
                        break;
                    }
                    $buffer = substr($buffer, $position + 2);
                    $mode = 'chunk-size';
                    continue;
                }
                if ($mode === 'trailer') {
                    $position = strpos($buffer, "\r\n");
                    if ($position === false) {
                        break;
                    }
                    $line = substr($buffer, 0, $position);
                    $buffer = substr($buffer, $position + 2);
                    if ($line === '') {
                        $done = true;
                    }
                    continue;
                }

                // close-delimited: everything left is body
                if ($onBytes($buffer) === false) {
                    $stopped = true;

                    return false;
                }
                $buffer = '';
            }

            if ($done) {
                return $buffer === '';
            }

            if ($shouldAbort !== null && $shouldAbort()) {
                $stopped = true;

                return false;
            }

            $read = fread($socket, self::READ_BYTES);
            if (is_string($read) && $read !== '') {
                $buffer .= $read;
                $lastByteAt = $this->clock->microtime();
                continue;
            }
            if ($this->timedOut($socket)) {
                if ($this->clock->microtime() - $lastByteAt > $idleSeconds) {
                    HttpTransportException::raise('LLM HTTP stream idle timeout.');
                }
                continue;
            }

            if ($mode !== 'close') {
                HttpTransportException::raise('LLM HTTP stream failed to open ({error}).', ['error' => 'closed mid-body']);
            }

            return true;
        }
    }

    /**
     * @param resource $socket
     */
    protected function timedOut($socket): bool
    {
        return stream_get_meta_data($socket)['timed_out'];
    }

    /**
     * @return array{0: int, 1: array<string, string>}
     */
    protected function parseHead(string $head): array
    {
        $status = 0;
        $headers = [];
        foreach (explode("\r\n", $head) as $line) {
            if ($line === '') {
                continue;
            }
            if (preg_match('#^HTTP/\d+(?:\.\d+)?\s+(\d+)#', $line, $matches) === 1) {
                $status = (int) $matches[1];
                $headers = [];
                continue;
            }
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if ($name !== '') {
                $headers[$name] = trim($value);
            }
        }

        return [$status, $headers];
    }

    protected function closeSocket(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }

        $this->socket = null;
        $this->socketKey = '';
        $this->socketUsedAt = 0.0;
    }

    /**
     * @param list<string> $streamLines
     */
    protected function extractStreamErrorDetail(array $streamLines): string
    {
        $detail = '';
        foreach ($streamLines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, 'data:')) {
                $line = trim(substr($line, 5));
            }

            if ($line === '' || $line === '[DONE]' || !str_starts_with($line, '{')) {
                continue;
            }

            $payload = json_decode($line, true);
            if (!is_array($payload)) {
                continue;
            }

            // Anthropic: {"type":"error","error":{...}} · OpenAI/Ollama: {"error":{"message":"..."}}
            $error = $payload['error'] ?? null;
            $message = '';
            if (is_string($error)) {
                $message = trim($error);
            } elseif (is_array($error)) {
                $message = is_string($error['message'] ?? null) ? trim($error['message']) : '';
            }

            if ($message !== '') {
                $detail = $message;
            }
        }

        return $detail;
    }
}
