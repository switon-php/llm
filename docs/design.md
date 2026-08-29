# Design Rationale {#design-rationale}

## Why does the caller append the step? {#core-problem}

An agent may have already saved a question before the first byte arrives. Creating another
step inside the adapter would give the same question two identities. The caller appends
a `Completion` with input and no output. The adapter walks earlier history, sends the pending
input once and fills that object. A listener can follow the same completion through the request.

The client adapts this history to the protocol. Provider tool-call fragments are merged by explicit
index when present, then by call ID. A fragment without either cannot be placed. Top-level tool
arguments must decode to a JSON object. For instance, OpenAI receives a separate
tool message per result. Anthropic receives tool result blocks. The conversation can keep
the same `ToolMessage` in both cases.

## Why clone a catalog entry? {#turn-scoped-client}

The catalog holds templates. `get()` clones the model and its HTTP client. A clone starts with
no socket. Repeated requests through that client can reuse one connection. A different caller
can resolve the same alias without sharing a partially read stream.

Agency resolves a client once per delivery. A tool round trip within that delivery can reuse
the client. Resuming a suspended turn starts another delivery and resolves the model again.

The transport reuses a socket only at a clean HTTP message boundary. Cancellation, an early
stop or unread bytes cause it to drop the socket. It also checks for a peer close and a
30-second idle limit before reuse. If a reused connection closes before any response header
bytes arrive, the transport retries once. A missing response cannot establish whether the
server processed the first submission.

## What does a provider send? {#wire-request}

An `AbstractLlm` adapter implements `buildWireRequest($requesting)` and returns
`[$url, $headers, $body]` with the body already encoded. The shared streaming loop
uses this tuple directly. Both built-in adapters reuse the same builder in `wireComplete()`
and read `$requesting->stream` to select the provider's streaming options.

## When is a streamed answer finished? {#core-choice}

A finish reason closes the answer. Usage can arrive in a separate frame. For an OpenAI-compatible
stream that finishes without usage, the client allows 300 ms for that frame. Usage, `[DONE]`
or normal end of response can end the wait sooner. Heartbeats cannot extend the deadline.
The socket checks it on a roughly 10 ms polling interval.

Content and tool fragments after the finish reason cannot extend the answer. A usage-only frame
can still be collected during the bounded tail. Content parts are encoded for the provider, while
local attributes remain outside the wire request. Expiring the
usage wait preserves the finish reason. Cancellation during generation has a different meaning.
It keeps partial text and discards tool calls so incomplete arguments cannot be executed.

## How are token counters combined? {#usage}

A forwarded child answer is not a new model call and is skipped when choosing the previous
assistant step for cache-rate calculations. A start frame may report input tokens and an initial output count. A later frame may report
cumulative output. Taking the largest reported value per counter preserves the input and avoids
adding the initial output twice. The aggregate owns its counters so a previously observed
`StreamDelta` keeps its original values.

## See also {#see-also}

- [Guide](README.md#llm-package)
- [FAQ](faq.md#llm-faq)
