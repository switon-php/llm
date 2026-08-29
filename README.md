# Switon LLM Package

[![LLM CI](https://img.shields.io/github/actions/workflow/status/switon-php/llm/ci.yml?branch=main&label=LLM%20CI)](https://github.com/switon-php/llm/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Keep `main` in application code and choose the actual model in a catalog. Switon turns the
same conversation into OpenAI-compatible Chat Completions or Anthropic Messages requests.

## Highlights

- Change a model or relay by moving an alias. Inspect its destination before making a request.
- Use the same pending `Completion` for a buffered reply or a stream.
- Cancel a stream while keeping the text received so far and discarding unfinished tool calls.
- Read token usage even when an OpenAI-compatible relay sends it just after the answer.
- Discover model routing, provider catalogs and context-window behavior through `llm-provider`, `model-catalog`, `model-routing` and `model-alias`.

## Installation

```bash
composer require switon/llm
```

## Quick Start

[Configure a model](docs/README.md#quick-start) and inject `Switon\Llm\LlmProvidersInterface` as `$providers`.

```php
use Switon\Ai\Charter;
use Switon\Ai\Completion;
use Switon\Ai\Message\UserMessage;
use Switon\Ai\Thread;
use Switon\Ai\Turn;

$llm = $providers->get('main');
$step = Completion::of(UserMessage::of('What is a cache hit?'));
$thread = Thread::of('demo');
$thread->turns[] = Turn::of('turn-1', [$step], model: $llm->model()->id);

$llm->complete($thread, Charter::of());
echo $step->output?->text();
```

## Documentation

- [Guide](docs/README.md) — Model selection, streaming, tools and catalog import.
- [Design](docs/design.md) — Who owns the conversation, the socket and the end of a stream?
- [FAQ](docs/faq.md) — Missing token counts, cancelled replies and provider failures.

## License

MIT.
