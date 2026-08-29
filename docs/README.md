# LLM Package {#llm-package}

`switon/llm` implements `Switon\Ai\LlmInterface`. Each client is bound to one model.
The caller supplies the conversation and decides what to do with the answer or tool calls.

**Key features:**

| Task | Entry point |
| --- | --- |
| Use the first configured model | Inject `Switon\Ai\LlmInterface` |
| Choose a route or alias | Inject `Switon\Llm\LlmProvidersInterface` and call `get()` |
| Get the whole answer | `complete($thread, $charter)` |
| Display fragments as they arrive | `stream($thread, $charter, $onDelta, $shouldAbort)` |

## Installation {#installation}

PHP 8.3+ with `ext-mbstring` through `switon/ai` is required.

```bash
composer require switon/llm
```

## Quick Start {#quick-start}

Put the following in `~/.switon/llm.yml`. Replace the example endpoint, API key and model
with values for your service. The OpenAI adapter appends `/chat/completions` to `baseUrl`.

```yaml
providers:
  relay:
    baseUrl: 'https://relay.example.com/v1'
    apiKey: 'replace-with-your-key'
    models:
      chat:
        model: 'example-chat'
        alias: [main, fast]
        window: 128k
```

The route is `relay/chat`. The model key `chat` alone is not a route. `main` and `fast`
both select this client. The request sends `example-chat` as the model name.

Inspect the catalog locally from a Switon application.

```bash
bash bin/console llm:list
bash bin/console llm:show main
```

`bash bin/console llm:ping main` sends a real request. Omitting the name selects the first model.

## How do I stream one answer? {#stream}

Inject `Switon\Llm\LlmProvidersInterface` as `$providers`. Append one pending step before the
call. The client fills and returns that same object. Do not append the return value again.

```php
use Switon\Ai\Charter;
use Switon\Ai\Completion;
use Switon\Ai\Message\UserMessage;
use Switon\Ai\StreamDelta;
use Switon\Ai\Thread;
use Switon\Ai\Turn;

$llm = $providers->get('main');
$step = Completion::of(UserMessage::of('Explain a cache hit in one sentence.'));
$thread = Thread::of('demo');
$thread->turns[] = Turn::of('turn-1', [$step], model: $llm->model()->id);

$llm->stream($thread, Charter::of(), static function (StreamDelta $delta): void {
    echo $delta->content;
});

$tokens = $step->usage?->total();
$calls = $step->toolCalls();
```

For a buffered answer, replace the stream call with `$llm->complete($thread, Charter::of())`.
The caller owns `TurnStatus` and persistence. Direct model calls leave both to the application.

### How do I stop or continue? {#tools}

- Pass a `shouldAbort` callable returning `true` to cancel during generation. Check `$step->isCancelled()`.
  The client retains partial text and reasoning, discards tool calls and keeps usage when available.
  Throwing from `onDelta` signals a failure.
- Inspect `$step->toolCalls()` after the call. Fragments can contain incomplete argument JSON.
  A host runs the tools and appends a new `Completion` with a `ToolMessage` containing the results.
  Use `ToolResult::of($call, $value)` to keep each result paired with its call.
- Tool-call argument JSON must be an object at the top level. Arrays nested inside that object are valid. A provider fragment without an index is matched by call ID, then kept in its own slot.
- For observability, `Switon\Llm\Event` provides `CompletionRequesting`, `CompletionDelta`,
  `CompletionResponded` and `CompletionFailed`. Callbacks receive individual fragments.
  Read the final token counts from `$step->usage`.

## Configuration {#configuration}

At boot, a catalog file replaces the provider and alias maps configured through DI.
A missing file leaves the DI maps intact. Set `file: null` on `Switon\Llm\LlmDiscoveryInterface`
to use only application configuration.

| Setting | Behavior |
| --- | --- |
| Provider `class` | Defaults to `Switon\Llm\OpenAi`. Set `Switon\Llm\Anthropic` for Messages. |
| `baseUrl`, `apiKey` | Provider connection settings. Include the version path. An empty key omits the authentication header. |
| Model `model` | Name sent to the endpoint. Set it explicitly, as omission sends an empty name. |
| `window`, `image`, `video` | Defaults are `128000`, `true` and `false`. A lowercase `k` means 1,000. |
| `timeout` | Idle seconds for reads and writes. Model overrides provider, then discovery defaults to 60. |
| `proxy` | Model overrides provider. Without an explicit proxy, loopback and `NO_PROXY` matches bypass environment proxies. |
| `efforts`, `extra` | Advertised effort levels and extra request fields. Set the per-call effort on `Charter`. |
| `passbackReasoning` | Controls replay of reasoning in history. The default follows open turns, with a DeepSeek-specific override. |

For Anthropic Messages use a provider entry like this. The adapter appends `/messages`.
Set the output limit in `extra` for endpoints that require it.

```yaml
providers:
  messages:
    class: Switon\Llm\Anthropic
    baseUrl: 'https://messages.example.com/v1'
    apiKey: 'replace-with-your-key'
    models:
      chat:
        model: 'example-messages'
        extra:
          max_tokens: 1024
```

### Import {#import}

`bash bin/console llm:import --dry` previews the catalog merge from local Codex, Claude Code,
OpenCode and Pi configuration. Import can copy credentials into `~/.switon/llm.yml`.
Review the destinations before writing. The table omits the API key.

Run `llm:import` without flags to create a catalog. An existing file requires `--force` to merge.
Entries sharing a protocol and base URL are combined. Existing nonempty keys are kept and
missing model ids are appended. Catalog import accepts both `baseUrl`/`base_url` and
`apiKey`/`api_key`, with camel case taking precedence when both are present. Sources include
Codex, Claude Code, OpenCode and Pi. Check the resulting endpoint supports the selected protocol.

### Option Discovery {#option-discovery}

```bash
bash bin/console config:options 'Switon\Llm\LlmDiscoveryInterface'
```

## Next {#next}

- [Design rationale](design.md#design-rationale) explains completion ownership and stream termination.
- [FAQ](faq.md#llm-faq) covers aliases, usage accounting and failed requests.
- AI discovery starts at `LlmProvidersInterface` with `llm-provider`, `model-catalog`, `model-routing` and `model-alias`.
