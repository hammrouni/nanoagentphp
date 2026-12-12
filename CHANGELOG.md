# Changelog

All notable changes to NanoAgent PHP are documented in this file.

### 0.7.0
1. Middleware: `Agent::middleware()` wraps provider calls and tool batches with `NanoAgent\Contracts\Interceptor`s. Opt-in: no middleware, no change. Built-ins:
   - `RetryInterceptor`: exponential backoff on `ProviderException`.
   - `FallbackInterceptor`: sends a failed call to backup providers in order; the response is tagged with the backup's `model` / `provider`, and `Agent::usage()` prices it at that model's rate.
   - `RateLimitInterceptor`: sliding-window cap on requests and/or reported tokens; waits for room up to `maxWaitSeconds`, then throws a 429 `ProviderException`. Limits one PHP process.
   - `ResponseCacheInterceptor`: answers identical requests (same messages and tools) from a cache. In-memory `ArrayResponseCache` by default, or any PSR-16 store. A hit reports zero usage and `cached: true`; on `stream()` the text is replayed to the token callback.
   - `BudgetStopInterceptor`: token and/or cost cap. Can price with a `RateTable` (`rateTable:` + `model:`) so the cap matches `Agent::usage()`; `maxTokens` is now optional, and a cost cap without any price is rejected. The check runs before each model call and tool batch, so the response that crosses the cap is still delivered and counted in `usage()` (it used to be thrown away after its tokens were spent); `isExceeded()` reports a reached cap.
   - `PiiScrubInterceptor`: regex redaction of outgoing messages and tool arguments.
   - `LoggingInterceptor`: one line per model call and tool batch (duration, tokens, tools, errors) to a PSR-3 logger or a callable; content only with `logContent: true`.
   - `Agent::providerFromConfig(array)` builds a provider from the same config array the constructor takes (e.g. a backup for `FallbackInterceptor`). `config.php.example` documents an optional `fallback` provider.
2. Guardrails: `Agent::guard()` refuses stop-listed tools and validates tool arguments against their JSON Schema before `execute()`; refusals go back to the model as structured results. `alsoBlocking()` / `alsoValidating()` combine both checks.
3. Governance: `setGovernance()` puts every tool call through a JSON rule engine (`PolicyEngine`, effects `allow` / `deny` / `require-approval`, deny-by-default for write tools) with block-and-callback `ApprovalService`; `setAuditLog()` records decisions in a hash-chained, verifiable `AuditLog`. All calls in a batch are decided and approved before any tool runs, and results reach the model in call order.
   - Fix: the `matches` condition resolves `.` / `..` path segments before matching, so `/docs/*` no longer matches `/docs/../etc/passwd`. Tools must still confine paths themselves.
   - Fix: JSON Schema `pattern` in argument validation now takes standard patterns without PHP delimiters (`^[a-z]+$`); a broken pattern rejects the call instead of raising a warning.
4. Multi-tenancy: `setRunContext()` sets tenant, session, run, trace and principal. Memory is wrapped in `TenantScopedMemory` so tenants sharing a store never see each other's history; switching tenant re-scopes the store and reloads history.
5. `LoopLimits` via `setLoopLimits()`: caps iterations, provider calls, tool calls and wall-clock time per call, with a message naming the limit. When a requested batch of tool calls trips the limit, the message says those calls were not run.
6. `Agent::streamSSE()`: generator of typed `StreamEvent`s (`token`, `tool` start/end, `done`) for Server-Sent Events. See [docs/sse-framing.md](docs/sse-framing.md).
7. `Orchestrator::run()`: sequential multi-agent chains; `examples/agent_chain.php` uses it.
8. Embeddings: `OpenAIEmbedder` (any OpenAI-compatible `/embeddings` endpoint) and an in-memory `CosineSimilarityIndex`; the knowledge-base example uses them.
9. Experimental `NanoAgent\Harness` building blocks (not wired into `Agent` yet): `ReplayProvider`, `DefaultContextAssembler`, `Trace`, `PluginKernel`, `MiddlewarePipeline`. Hardening from review:
   - `PluginKernel` refuses entrypoints outside the plugin's folder (absolute paths, `..`, escaping symlinks). A failed `loadFromDirectory()` registers nothing. A service clash never leaves a half-registered plugin. Folder plugins can require plugins registered in code.
   - `DefaultContextAssembler` drops a tool request together with its tool results, so trimmed history stays valid for the provider. The prompt and the messages share one token budget. Blank tenant and session ids are rejected and ids are trimmed.
   - `ReplayProvider::stream()` emits whole UTF-8 characters instead of bytes.
   - New guide [docs/harness.md](docs/harness.md), site article 16 and the example `examples/harness.php`.
10. `setMemory()` now rejects an empty session id.
11. Still runs on PHP 8.0: value objects use `@readonly` docblocks instead of the 8.1 `readonly` keyword. PHPStan now checks against PHP 8.0 (`phpVersion: 80000`), and `composer.json` pins the platform to PHP 8.0 so the lock file installs on every CI version. Run `composer update` once to refresh `composer.lock`.
12. Cost accounting: `Agent::usage()` returns a `SessionUsage` roll-up (input/output/total tokens, estimated cost) across every provider response. Each response logs a structured `usage` event (`UsageEntry`) to the `ActivityLogger`. Costs come from a built-in, editable `RateTable` (`$agent->rateTable()`, `setRateTable()`), or pass your own via `new Agent($llm, rateTable: ...)`; `resetUsage()` starts a new tally. Providers that omit usage fields are accounted as zero, never fabricated.
13. Added `SECURITY.md`, `.editorconfig` and `.gitattributes`.
14. The middleware, guardrails, governance, harness, multi-tenant and cost accounting examples are working apps against your configured provider (form, real model calls, activity log), like the other examples.
15. `Agent::getActivityEvents()` returns the structured events behind `getActivityLog()` (`event`, `data`, `timestamp`), so you can build your own view of a run.
16. Example pages redesigned in the site's look (IBM Plex, ink and brass) with a light and dark theme (follows the OS, toggle remembered). Each page shows its request form, the answer (Markdown rendered safely) and a step-by-step timeline of model calls and tool calls, with blocked calls marked. The index groups the examples as a learning path.
17. Removed `scripts/make_icons.py`; the generated logo and icon files in `logos/` and `site/assets/` stay as committed.
18. OpenAI-compatible streaming: the usage block sent in the final chunk (`stream_options.include_usage`) is now captured, and empty keep-alive / role-only chunks no longer reach the token callback.
19. `getTenantId()`, `getRunId()`, `getTraceId()` and `getAuditLog()` read back the run context and audit log set on an agent.

### 0.6.0
1. MCP allowlist: `registerMcpServer($client, ['tool_a'])` registers only the tools you name. Every registered tool ships its JSON Schema on every turn, so this is how you keep a large server's cost down. Unknown names are ignored, not an error.
2. Calling `registerMcpServer()` again on the same client now reconciles instead of duplicating: tools dropped from the allowlist are removed from the agent, kept ones are untouched, and locally registered tools are never affected.

### 0.5.0
1. Persistent memory: `Agent::setMemory()` keeps conversations across requests, with `ArrayMemory`, `FileMemory` and `PdoMemory` (SQLite, MySQL, PostgreSQL) drivers, or your own via `NanoAgent\Contracts\Memory`. See the [PdoMemory guide](docs/pdo-memory.md).
2. Clarified in the README that all providers are covered by the mocked unit test suite.

### 0.4.0
1. MCP (Model Context Protocol) client support: connect to any Streamable HTTP MCP server and register its tools with `registerMcpServer()`.

### 0.3.0
1. Inject a custom provider directly into `Agent`, no config array needed.
2. Configure `temperature`, `max_tokens`, and a custom `base_url` per provider.
3. Streaming now supports tool calls.
4. More reliable request encoding for non-English text.

### 0.2.0
1. HTTP requests now have timeouts and surface real API errors instead of hanging or failing silently.
2. Tool-calling loops are capped to avoid runaway API usage.
3. Task context no longer leaks between calls.
4. Added static analysis (PHPStan) and a wider PHP version test matrix (8.0–8.4).

### 0.1.0
First public release.
