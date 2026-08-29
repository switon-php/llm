# LLM FAQ {#llm-faq}

## Why does the default model work but `main` fails? {#names}

`get('')` selects the first catalog model. `main` needs an explicit alias. Run `llm:show main`
to see where it points. Discovery keeps the first model that claims an alias. Top-level
`aliases` are applied afterwards and cannot replace those claims. Prefer a full route for
the target because a short target matches the first model with that key.

## Why does changing the charter leave the model unchanged? {#lookup}

The client is already bound to a model. Resolve another route with `LlmProvidersInterface::get()`
to switch. Use `Charter` for the prompt, tools, tool choice and per-request effort.
`all()` returns the catalog templates themselves. Modifying a template can affect future lookups.

## Why did I get text but no token count? {#usage}

`null` means the client received no recognized usage. The provider may omit it, the stream
may have been cancelled, or usage may have arrived after the [bounded wait](design.md#core-choice).
Read `$step->usage?->total()` after `stream()` returns. The total adds input and output.
Cache reads and writes are already included in input. A direct child reply forwarded with
`as_reply` does not add a parent model call, and a missing usage value does not create one.

## Why does a long answer outlive the timeout? {#timeout}

The default 60 seconds limits idle time, so a healthy stream can run longer. Connection setup
has a separate 10-second limit. For an application deadline, pass a `shouldAbort` callback
and check `isCancelled()` on the returned completion.

## Why is the reply empty? {#empty}

Check `$step->toolCalls()` and the assistant's `$parts`. A tool request can have no prose,
and an OpenAI refusal is a `Switon\Ai\Part\RefusalPart`. A tool result must be supplied by
the host before asking for the next response.

## Which exception should I handle? {#failures}

| Symptom | Exception |
| --- | --- |
| Unknown route | `Switon\Llm\Exception\ConfigurationException` |
| Connection or idle timeout | `Switon\Llm\Exception\HttpTransportException` |
| Non-2xx response | `Switon\Llm\Exception\HttpStatusException` exposes `getStatusCode()` and `getResponseBody()` |
| Provider error inside a successful HTTP response | `Switon\Llm\Exception\ProviderErrorException` |
| Recognized context overflow | `Switon\Ai\Exception\ContextLengthExceededException` |
| Unusable tool argument JSON | `Switon\Ai\Exception\InvalidToolArgumentsException` |

For a recognized context overflow, shorten the input before retrying. The original HTTP
exception is available through `getPrevious()` when the failure came from an HTTP status.

## Why did import create a second provider? {#import-fields}

The importer matches protocol and canonical base URL. It reads both `baseUrl` and `base_url`,
and both `apiKey` and `api_key`. Camel-case fields win when both spellings exist. Use
`llm:import --dry` to inspect the merge before writing.

## Does looking up a model contact the provider? {#ping}

Catalog discovery, `llm:list` and `llm:show` are local. `llm:ping`, `complete()` and `stream()`
send requests. See [import](README.md#import) to preview a catalog merge without writing it.
