# Design Rationale {#design-rationale}

`switon/llm` keeps model lookup in one catalog and the chat call on the model you named.

## See also {#see-also}

- [LLM Package](README.md) — usage and configuration
- [FAQ](faq.md#llm-faq) — setup and lookup

---

## Core Problem {#core-problem}

Chat setup drifts once an app talks to more than one host: hard-coded URLs, short names that silently pick the wrong model, and window or media flags guessed from the model string.

## Primary Goal {#primary-goal}

Name a model, call it, and leave the agent loop and thread storage outside this package.

- **Benefit:** one catalog, one lookup rule.
- **Cost:** window, image, video, and effort levels are written on the model. They are not inferred.

## Core Choice {#core-choice}

The catalog is filled at boot. The host is contacted only when a reply is requested.

An empty name is the first model. Any other unknown name is rejected. The first declaration of an alias wins.

## Turn-Scoped Client {#turn-scoped-client}

Catalog entries are templates. `LlmProvidersInterface::get()` clones one. `Loop::drive` calls `get()` once and keeps that copy for every step. Config on the copy is frozen for the drive. `AbstractLlm::__clone()` copies `Model` and the HTTP client; process services (clock, events, ref reader) stay shared. `LlmDiscovery` builds one client per catalog model, so two models never share a socket or a provider-level `proxy`. The HTTP client holds one keep-alive socket, opened on the first call, and frames each response itself so the socket ends on a message boundary. A socket is kept only after a `Content-Length` or chunked body reached its end with no bytes left over. An abort, a close-delimited body, bytes past that frame, a `Connection: close` response, or 30 seconds idle drops it. A reused socket that closes before the status line is opened once more. Writes idle out on the same cap as reads. `__clone()` drops that slot without closing the parent. The copy is dropped when the drive returns, including suspend and cancel. A later resume `get()`s again. `all()` is the catalog, not a clone.
