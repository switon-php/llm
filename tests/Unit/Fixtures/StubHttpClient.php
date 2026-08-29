<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit\Fixtures;

use Switon\Llm\Exception\HttpStatusException;
use Switon\Llm\Http\ClientInterface;
use Switon\Llm\Http\Response;
use Error;

/** @internal Test double for {@see ClientInterface}. */
class StubHttpClient implements ClientInterface
{
    /**
     * Request log. Shared across clones so {@see \Switon\Llm\LlmProviders::get()} copies still record here.
     * Built on first use: a subclass constructor may skip `parent::__construct()`.
     *
     * @var null|object{posts: list<array{url: string, headers: array<string, string>, body: string, timeout: int}>, streams: list<array{url: string, headers: array<string, string>, body: string, timeout: int}>}
     */
    protected ?object $calls = null;

    public string $responseBody = '';

    public int $responseStatusCode = 200;

    /** @var array<string, string> */
    public array $responseHeaders = [];

    /** @var list<string> */
    public array $streamLines = [];

    public function __construct()
    {
        $this->calls();
    }

    /**
     * @return object{posts: list<array{url: string, headers: array<string, string>, body: string, timeout: int}>, streams: list<array{url: string, headers: array<string, string>, body: string, timeout: int}>}
     */
    protected function calls(): object
    {
        return $this->calls ??= (object) ['posts' => [], 'streams' => []];
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'posts', 'streams' => $this->calls()->$name,
            default => throw new Error('Undefined property $' . $name),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'posts' || $name === 'streams';
    }

    public function post(string $url, array $headers, string $body, int $timeout = 60): Response
    {
        $this->calls()->posts[] = compact('url', 'headers', 'body', 'timeout');
        if ($this->responseStatusCode < 200 || $this->responseStatusCode >= 300) {
            throw HttpStatusException::of('LLM HTTP request failed ({status_code}).', [
                'status_code' => $this->responseStatusCode,
                'body' => $this->responseBody,
            ]);
        }

        return new Response($this->responseStatusCode, $this->responseBody, $this->responseHeaders);
    }

    public function stream(
        string $url,
        array $headers,
        string $body,
        int $timeout,
        callable $onLine,
        ?string &$finishReason = null,
        ?callable $shouldAbort = null,
    ): void {
        $this->calls()->streams[] = compact('url', 'headers', 'body', 'timeout');

        foreach ($this->streamLines as $line) {
            if ($finishReason !== null && $finishReason !== '') {
                return;
            }

            if ($shouldAbort !== null && $shouldAbort()) {
                return;
            }

            $onLine($line);

            if ($finishReason !== null && $finishReason !== '') {
                return;
            }
        }
    }
}
