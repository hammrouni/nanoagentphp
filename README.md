<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="logos/logo-full-light-800.png">
    <img src="logos/logo-full-800.png" alt="NanoAgent" width="420">
  </picture>
</p>

<h1 align="center">NanoAgent PHP</h1>

<p align="center">
  <a href="https://github.com/hammrouni/nanoagentphp/actions/workflows/ci.yml"><img src="https://github.com/hammrouni/nanoagentphp/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://packagist.org/packages/hammrouni/nanoagent"><img src="https://img.shields.io/packagist/v/hammrouni/nanoagent?style=flat-square&logo=composer" alt="Latest Version on Packagist"></a>
  <a href="https://packagist.org/packages/hammrouni/nanoagent"><img src="https://img.shields.io/packagist/dt/hammrouni/nanoagent?style=flat-square&logo=packagist" alt="Total Downloads"></a>
  <a href="https://github.com/hammrouni/nanoagentphp/blob/main/LICENSE"><img src="https://img.shields.io/github/license/hammrouni/nanoagentphp?style=flat-square&color=yellow" alt="License"></a>
  <a href="https://packagist.org/packages/hammrouni/nanoagent"><img src="https://img.shields.io/packagist/php-v/hammrouni/nanoagent?style=flat-square&logo=php" alt="PHP Version"></a>
  <a href="https://github.com/hammrouni/nanoagentphp"><img src="https://img.shields.io/github/stars/hammrouni/nanoagentphp?style=flat-square&logo=github" alt="GitHub Stars"></a>
  <a href="https://github.com/hammrouni/nanoagentphp/issues"><img src="https://img.shields.io/github/issues/hammrouni/nanoagentphp?style=flat-square&logo=github" alt="GitHub Issues"></a>
</p>

<p align="center"><strong>Add AI agents to your PHP app in an afternoon - local-first, no Python sidecar, no framework to learn.</strong></p>

<p align="center">
  <code>composer require hammrouni/nanoagent</code> &nbsp;·&nbsp; PHP 8.0–8.4 &nbsp;·&nbsp; 0 runtime dependencies &nbsp;·&nbsp; MIT
</p>

---

<p align="center"><a href="https://hammrouni.github.io/nanoagentphp/">📖 Full documentation &amp; interactive examples</a></p>

## Why this exists

Most "AI agent" libraries assume you'll bolt a Python microservice behind your app, manage a fleet of config files, or adopt a whole framework. In existing PHP environments - where your service is already talking to legacy databases, internal APIs, and core business logic - that overhead is the wrong shape. You don't need a sidecar. You need a small, boring, local library you can `composer require` into the PHP you already run, hand it your own functions, and ship.

NanoAgent is that library. It is deliberately **lightweight and local-first**: one Composer package, zero runtime dependencies, no DSL, no framework lock-in, and memory that lives in your own files or database. It points at whichever provider you configure - a hosted API *or* a local model behind a compatible endpoint - so the agent can run right alongside your existing infrastructure.

## What it does

* **⚡ One config array, any provider.** OpenAI, Groq, Anthropic, DeepSeek, OpenRouter - or any OpenAI-compatible endpoint, including a **local** model server. Swap in one line.
* **🛠️ Tool-first architecture.** Map plain PHP functions as tools the agent calls - your database, your APIs, your device telemetry.
* **🔌 MCP compatible.** Works with any Model Context Protocol server (Streamable HTTP). Register remote tools alongside your local ones with full allowlisting - complementary to, not competing with, the official [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk).
* **🧠 Persistent memory.** Conversations survive across requests via pluggable drivers: files, SQLite, MySQL, PostgreSQL, or your own.
* **💰 Cost accounting.** Each provider response's token usage is logged per turn, rolled up per session with `Agent::usage()`, and priced from a built-in, editable rate table. Providers that omit usage fields are accounted as zero, never fabricated.
* **🛡️ Guardrails and governance.** Stop lists, JSON Schema argument checks, a JSON policy engine with human approval, and a hash-chained audit log - every tool call is checked before it runs.
* **🧩 Middleware.** Opt-in interceptors for retry with backoff, fallback to a backup provider, rate limiting, response caching, token/cost budgets, PII scrubbing and logging; write your own in a few lines.
* **🏢 Multi-tenant by design.** Run context per tenant/session/principal, tenant-scoped memory, and loop limits (iterations, tool calls, deadline).
* **📡 SSE-ready streaming.** `streamSSE()` yields typed token/tool/done events for browsers.
* **💎 Minimal footprint.** One package, no hidden magic, easy to audit.


## How it works

```
+--------------+     +--------------+     +------------------+     +--------------+
|  Your PHP    |     |    Agent     |     |   Interceptors   |     |   Provider   |
| application  |---->| (NanoAgent)  |---->| retry/budget/PII |---->|  (LLM API)   |
+--------------+     +------+-------+     +------------------+     +--------------+
                            |
          +-----------------+------------------+
          |                 |                  |
   +------+-------+  +------+-------+  +-------+--------+
   |    Tools     |  |    Memory    |  |  Governance    |
   | (PHP funcs,  |  | (File/SQL/.. |  | policy, guard, |
   |  MCP)        |  |  per tenant) |  | approval, audit|
   +--------------+  +--------------+  +----------------+
```

`Agent` orchestrates the loop: it assembles the prompt from your system prompt + context + history,
sends it to the `Provider`, executes any tool calls the model requests, and feeds results back
until the model returns a final answer. `Memory` loads and persists conversation history between
requests. `Tools` are plain PHP functions you register - they run in your process with your
privileges.

## 🚀 Quick Start

### Prerequisites
- **PHP 8.0** or higher (8.4 tested in CI)
- **Composer**

### 1. Install
```bash
mkdir my-agent-project && cd my-agent-project
composer require hammrouni/nanoagent
```

### 2. Point it at a provider
A minimal agent - note it takes a plain config array, so a **local** model behind an OpenAI-compatible `base_url` works the same way as a hosted one:

```php
<?php
use NanoAgent\Agent;

$agent = new Agent(llm: [
    'provider' => 'groq',
    'model'    => 'llama-3.3-70b-versatile',
    'api_key'  => getenv('GROQ_API_KEY'),
    // 'base_url' => 'http://localhost:8080/v1', // e.g. a local model server
]);

echo $agent->chat('Explain what NanoAgent does, in one sentence.');
```

> **See it in action:** the `examples/` directory has runnable demos - open `examples/chat.php` in a browser for a live tool-calling + memory demo. A short GIF walkthrough will land here in the next release.

Or load the array from a file (see `NanoAgent/config.php.example`):
```php
$config = require __DIR__ . '/config.php';
$agent  = new Agent(llm: $config);
```

### 3. Give it a tool
```php
use NanoAgent\Tools\FunctionTool;

$calculator = new FunctionTool(
    name: 'calculator',
    description: 'Add two numbers',
    parameters: [
        'type' => 'object',
        'properties' => [
            'a' => ['type' => 'integer', 'description' => 'First number'],
            'b' => ['type' => 'integer', 'description' => 'Second number'],
        ],
        'required' => ['a', 'b'],
    ],
    callable: fn(array $args) => $args['a'] + $args['b'],
);

$agent = new Agent(llm: [ /* ... */ ], tools: [$calculator]);
echo $agent->chat('What is 17 + 25?');
```

> **Want to run it fully locally?** Point `base_url` at a local OpenAI-compatible server (e.g. `http://localhost:8080/v1`) with `provider => 'openai'`. The agent, your tools, and your memory all stay on the same host - no cloud round-trip.

## 🛠️ Tools & MCP

**MCP:** register every tool a [Model Context Protocol](https://modelcontextprotocol.io) server exposes in one call - they behave exactly like local tools from there on.
```php
use NanoAgent\Mcp\McpClient;

$mcpClient = new McpClient('https://mcp.deepwiki.com/mcp');
$names = $agent->registerMcpServer($mcpClient);
echo $agent->chat('Ask the facebook/react repo what it does.');
```

Every registered MCP tool ships its full JSON Schema to the model **on every turn**, so a server with 50 tools costs 50 tool definitions per request. Pass an allowlist to register only the ones you need:
```php
$names = $agent->registerMcpServer($mcpClient, allowlist: ['ask_question']);
```

**Which names?** Ask the server directly with `McpClient::listTools()` — it returns every tool it exposes, with descriptions, and registers nothing:
```php
use NanoAgent\Mcp\McpClient;

$mcpClient = new McpClient('https://mcp.deepwiki.com/mcp');

foreach ($mcpClient->listTools() as $tool) {
    echo $tool['name'], "\n";                 // -> the name you put in the allowlist
    echo ($tool['description'] ?? ''), "\n";  // -> so you know what it's for
}
```

Each entry is `['name' => ..., 'description' => ..., 'inputSchema' => [...]]`. Skip the allowlist on a first call to just register everything and read the names back:
```php
$names = $agent->registerMcpServer($mcpClient);   // no allowlist -> registers all
print_r($names);                                  // then re-register narrowed
```

Keep the same `$mcpClient` object for both: the MCP handshake is memoized per client, so re-using it skips a re-initialize (the `tools/list` call itself is repeated). Note that there is no `Agent::getTools()` — the return value of `registerMcpServer()` is the only listing of what the agent currently holds.

Calling `registerMcpServer()` again on the same client **reconciles** rather than duplicates: tools you keep are untouched, tools you drop are removed from the agent, and locally registered tools are never affected. A name the server doesn't expose is ignored, not an error - handy when the allowlist comes from config.

## 🧠 Persistent Memory

PHP forgets everything between requests. Attach a memory driver and the agent loads the conversation for a session, then saves it after every completed `chat()` / `stream()` call.

```php
use NanoAgent\Memory\FileMemory;

$agent = new Agent(llm: [ /* ... */ ]);
$agent->setMemory(new FileMemory(__DIR__ . '/storage/memory'), sessionId: "user-$userId");
echo $agent->chat($_POST['message']);
```

| Driver | Storage | Requires |
| --- | --- | --- |
| `ArrayMemory` | Current process only (tests, workers) | - |
| `FileMemory` | One JSON file per session | - |
| `PdoMemory` | SQL table (SQLite, MySQL, PostgreSQL) | `ext-pdo` + driver |

```php
use NanoAgent\Memory\PdoMemory;
$agent->setMemory(PdoMemory::sqlite(__DIR__ . '/memory.sqlite'), $sessionId);
$agent->setMemory(new PdoMemory($existingPdo), $sessionId); // creates `nanoagent_memory` if missing
```

See the [PdoMemory guide](docs/pdo-memory.md) for MySQL/PostgreSQL connections, table schemas and cleanup.
Need another backend (Redis, a framework cache, Eloquent)? Implement `NanoAgent\Contracts\Memory`: `load()`, `save()`, `clear()`.

## 💰 Cost accounting

Every provider response is accounted: tokens the provider reported (zero when it reported none) are priced and added to a per-session roll-up. Nothing is guessed - a provider that omits `usage` yields zeros, an unknown model costs `0.0`, and tokens are still counted.

```php
$agent->chat('Summarise this document');
$agent->chat('Now translate it');

$usage = $agent->usage();               // NanoAgent\Usage\SessionUsage
echo $usage->inputTokens;                // int   - prompt tokens across all responses
echo $usage->outputTokens;               // int   - completion tokens
echo $usage->totalTokens;                // int   - the provider's total when it sent one, else in + out
echo $usage->estimatedCost;             // float - USD, from the rate table
echo $usage;                             // "Tokens: 902 input, 132 output, 1034 total | Cost: $0.003575"
print_r($usage->toArray());              // ['inputTokens' => ..., 'outputTokens' => ..., 'totalTokens' => ..., 'estimatedCost' => ...]
```

A tool-calling loop counts every provider round-trip inside it. The roll-up lives in memory on the Agent and is **not** written to the memory driver; `resetUsage()` zeroes it.

### Rate table

Costs come from `NanoAgent\Usage\RateTable` (USD per 1K tokens). The built-in table covers the default models of each provider; edit it at runtime or pass your own:

```php
$agent->rateTable()->setRate('my-finetune', inputCost: 0.001, outputCost: 0.002);
$agent->rateTable()->removeRate('gpt-4o');

// Your own table instead of the built-in one:
$agent = new Agent($llm, rateTable: new RateTable(['my-finetune' => ['input' => 0.001, 'output' => 0.002]]));

// Disable pricing entirely (tokens are still counted):
$agent = new Agent($llm, rateTable: new RateTable([]));
```

### Per-turn log entries

With activity logging on, each response appends a structured `usage` event carrying a `NanoAgent\Usage\UsageEntry` (`promptTokens`, `completionTokens`, `totalTokens`, `estimatedCost`, `model`, `provider`, `timestamp`) to the `ActivityLogger`:

```php
$agent->enableActivityLogging();
$agent->chat('Hi');
print_r($agent->getActivityLog());
// [0] => "💰 Usage: 142 in / 28 out / 170 total tokens on gpt-4o (OpenAI) — est. $0.000635"
```

For the raw events instead of formatted lines, `$agent->getActivityEvents()` returns every entry in order as `['event' => ..., 'data' => ..., 'timestamp' => ...]`: `message.user`, `request.start` / `request.end`, `usage`, `tool.execute` (name and arguments), `tool.result` (output), `memory.*`. The examples build their step-by-step timeline from it.

A custom handler set with `setEventHandler()` receives the same `('usage', UsageEntry)` event. Providers surface normalized counts on the response as `$response['usage']` (`prompt_tokens`, `completion_tokens`, `total_tokens`), which is also what `BudgetStopInterceptor` reads.

For a hard stop priced the same way, give `BudgetStopInterceptor` the same table: `new BudgetStopInterceptor(maxCostUsd: 0.50, rateTable: $agent->rateTable(), model: 'gpt-4o')` (see [Middleware](#-middleware-interceptors)). A response served from `ResponseCacheInterceptor` reports zero usage; one served by `FallbackInterceptor` is priced at the backup's model.

Streaming note: OpenAI-compatible APIs only include `usage` in a stream when `stream_options.include_usage` is set - add it via the provider `options` if you want streamed turns priced.

## 📡 Typed streaming for SSE

`stream()` pushes raw text into a callback. `streamSSE()` is an opt-in generator that yields typed `StreamEvent`s (`token`, `tool` with `start`/`end` phases, and one final `done`) so a browser can dispatch on `type`:

```php
header('Content-Type: text/event-stream');
foreach ($agent->streamSSE($_GET['q']) as $event) {
    echo 'data: ' . json_encode($event->toArray()) . "\n\n";
    flush();
}
```

Event schema, ordering rules and a browser consumer: [SSE framing guide](docs/sse-framing.md).

## 🧩 Middleware (interceptors)

Wrap every provider call and tool batch with `Agent::middleware()`. Each interceptor can change the request, answer it itself, retry it, or stop the run. Middleware is opt-in: with none registered, the Agent behaves exactly as before.

| Interceptor | What it does |
| --- | --- |
| `RetryInterceptor` | Retries a `ProviderException` (timeout, 429, 5xx) with exponential backoff and jitter. |
| `FallbackInterceptor` | When the primary fails, sends the same request to backup providers, in order. |
| `RateLimitInterceptor` | Keeps requests and/or tokens under a per-window limit; waits for room, or throws a 429 `ProviderException`. |
| `ResponseCacheInterceptor` | Answers identical requests from a cache (in-memory or any PSR-16 store). A hit costs zero tokens. |
| `BudgetStopInterceptor` | Stops the run once a token or dollar cap is reached. Prices with the `RateTable`, like `usage()`. |
| `PiiScrubInterceptor` | Redacts personal data (regex) from outgoing messages and tool arguments. |
| `LoggingInterceptor` | One log line per model call and tool batch: duration, tokens, tools, errors. PSR-3 or a callable. |

First registered = outermost: it sees the request first and the response last. A good default order:

```php
use NanoAgent\Interceptors\{PiiScrubInterceptor, LoggingInterceptor, ResponseCacheInterceptor,
    BudgetStopInterceptor, FallbackInterceptor, RetryInterceptor, RateLimitInterceptor};
use NanoAgent\Providers\Groq;

$agent->middleware(
    new PiiScrubInterceptor(['/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]']),  // 1. nothing below sees raw PII
    new LoggingInterceptor($psr3Logger),                         // 2. logs every call, cache hits included
    new ResponseCacheInterceptor(ttlSeconds: 3600),              // 3. a hit stops here: no budget, quota or network
    new BudgetStopInterceptor(maxCostUsd: 0.50, rateTable: $agent->rateTable(), model: 'gpt-4o'), // 4. hard $ cap
    new FallbackInterceptor([new Groq($groqKey)]),               // 5. primary failed for good: use the backup
    new RetryInterceptor(maxRetries: 2, baseDelayMs: 500),       // 6. retry the primary first
    new RateLimitInterceptor(maxRequests: 60, maxTokens: 100000) // 7. every real attempt counts (per minute)
);
```

Use only the ones you need; the order above still applies to the subset.

**Fallback.** Backups are tried in order on a `ProviderException` (pass `shouldFallback:` to choose which errors). The answer is tagged with the backup's model, so `usage()` prices it at that model's rate. Backups are called directly: interceptors registered *after* `FallbackInterceptor` don't run for them, so register `PiiScrubInterceptor` *before* it.

**Rate limit.** `perSeconds` sets the window (default 60), `maxWaitSeconds` how long a call may wait (default 60; `0` = throw at once). The counter lives in the interceptor, so it limits one PHP process (CLI script, worker, queue consumer). It does not coordinate separate web requests; use a gateway or Redis-based limiter for that.

**Cache.** The key is a hash of the exact messages and tool definitions. The model is not part of it, so give each model its own `keyPrefix` when they share a store. The default store lives for one process; pass a PSR-16 cache to share answers across requests:

```php
new ResponseCacheInterceptor($psr16Cache, ttlSeconds: 3600, keyPrefix: 'gpt4o.', cacheToolCalls: true);
```

A hit returns `usage` of zero and `cached: true`; on `stream()` the cached text goes to your callback in one chunk. Only cache when the same input may get the same answer.

**Budget.** `maxTokens`, `maxCostUsd`, or both. The check runs before each model call and tool batch: the response that crosses the cap is still delivered and counted in `usage()`, then nothing new is spent (`isExceeded()` tells you in advance). For dollars, pass `rateTable:` and `model:` to price input and output tokens like `Agent::usage()`; `costPer1kTokens:` is a flat rate used when no table rate applies. One instance is one budget; share it between agents for a shared cap, `reset()` to start over.

**Logging.** Content (messages, answers, tool arguments) is logged only with `logContent: true`, cut to `maxContentLength` characters. Failures are logged at `error` and rethrown unchanged.

**Your own.** Implement `NanoAgent\Contracts\Interceptor` (`onSend`, `onStream`, `onRunToolCalls`). Call `$next()` to continue with the same arguments, or `$next(...$changed)` to replace them downstream.

Caveats: a retried or fallen-back `stream()` call replays tokens already sent to your callback; `PiiScrubInterceptor` also scrubs the arguments your tools receive; `onRunToolCalls` cannot see tool results.

Working example: [examples/middleware.php](examples/middleware.php) · site article: [Middleware for PHP AI Agents](https://hammrouni.github.io/nanoagentphp/articles/12-middleware.html).

## 🛡️ Guardrails

Refuse dangerous tools and validate arguments against each tool's JSON Schema **before** `execute()` runs. A refused call is fed back to the model as a structured error, so it can correct itself.

```php
use NanoAgent\Guardrail\Guardrail;

$agent->guard(Guardrail::validateArguments()->alsoBlocking(['shell', 'delete_file']));
```

`Guardrail::none()`, `Guardrail::withStopList([...])` and `Guardrail::validateArguments()` are the starting points; `alsoBlocking()` / `alsoValidating()` combine them. See [examples/guardrails.php](examples/guardrails.php).

## 🏛️ Governance: policy, approvals, audit

For agents that act on real systems, put every tool call through a rule engine. Rules come from a JSON file (first match wins; deny by default for write and unknown tools); effects are `allow`, `deny` or `require-approval`.

```php
use NanoAgent\Governance\{PolicyEngine, ApprovalService, ApprovalRequest, AuditLog};

$agent->setRunContext(tenantId: 'acme', sessionId: $sessionId, roles: ['editor'], principalId: $userId);
$agent->setGovernance(
    PolicyEngine::fromFile(__DIR__ . '/policy.json'),
    new ApprovalService(fn(ApprovalRequest $r) => askHumanToApprove($r)) // block-and-callback
);
$agent->setAuditLog($audit = new AuditLog());

$agent->chat('Update /docs/guide.md');
$audit->verify();   // hash chain intact?
$audit->export();   // entries with prevHash/hash, for external storage
```

Rules match on `roles`, `tools` (wildcards such as `mcp:*`) and optional `when` conditions over `args.*` and `ctx.*` (`eq`, `neq`, `in`, `not_in`, `contains`, `gt`/`gte`/`lt`/`lte`, `matches`, `exists`, combined with `all`, `any` and `not`). A sample lives in [`NanoAgent/Governance/policy.json`](NanoAgent/Governance/policy.json). Denied calls never execute; the model receives a `tool_denied` result naming the rule.

## 🏢 Multi-tenant runs and loop limits

`setRunContext()` scopes an Agent to a tenant, session and principal. Any memory driver is wrapped in `TenantScopedMemory`, so two tenants sharing one database (or one session id) never see each other's history. Calling it again with another tenant re-scopes the store and reloads history from that tenant's key.

```php
use NanoAgent\Harness\Context\LoopLimits;

$agent->setRunContext('acme', 'chat-42', runId: null, traceId: $requestId);
$agent->setMemory(new PdoMemory($pdo), 'chat-42');           // stored under a tenant-scoped key
$agent->setLoopLimits(new LoopLimits(maxIterations: 8, maxProviderCalls: 8, maxToolCalls: 20, deadline: microtime(true) + 30));
```

`LoopLimits` complements `setMaxIterations()`: it also caps tool calls and wall-clock time, and throws `AgentException` naming the limit that tripped.

## 🔗 Multi-agent chains

`Orchestrator::run()` runs agents in order, feeding each one's output to the next:

```php
use NanoAgent\Orchestrator;

$result = Orchestrator::run([$researcher, $writer], 'Solar power in 2026', [
    'input_prefixes' => [1 => "Write a short post based on these facts:\n\n"],
]);
echo $result['final_output'];   // $result['results'] has every agent's output
```

## 🔎 Embeddings and vector search

A dependency-free building block for small RAG setups:

```php
use NanoAgent\Embedding\{OpenAIEmbedder, CosineSimilarityIndex};

$embedder = new OpenAIEmbedder('https://api.openai.com/v1/embeddings', getenv('OPENAI_API_KEY'));
$index = new CosineSimilarityIndex();
foreach ($docs as $id => $text) {
    $index->add($id, $embedder->embed($text));
}
$hits = $index->topK($embedder->embed('How do I reset the PLC?'), 3);
```

Works with any OpenAI-compatible `/embeddings` endpoint, including local ones (Ollama, LM Studio). The index is in-memory; use a vector database for large corpora. See [examples/knowledge_base_search.php](examples/knowledge_base_search.php).

## 🧪 Harness building blocks (experimental)

`NanoAgent\Harness` holds the pieces around the agent loop: who a run is for, fitting history into a token budget, loading tools as plugins, recording what happened, and testing offline. Only `LoopLimits` is used by `Agent` today; the rest you wire in with a few lines, and their API may change.

* `Context\DefaultContextAssembler` - validates run input into a `RunContext` and trims history to a token budget shared with the prompt (system and pinned messages kept, tool requests and results dropped together).
* `Context\LoopLimits` - caps on iterations, provider calls, tool calls and time (`Agent::setLoopLimits()`).
* `Provider\ReplayProvider` - scripted responses for deterministic tests; records every request.
* `Trace\Trace` - ordered events stamped with tenant/session/run identity; feed it from `setEventHandler()`.
* `Plugin\PluginKernel` - loads plugin folders from `plugin.json` manifests in dependency order, all or nothing.
* `Middleware\MiddlewarePipeline` - a generic middleware chain for your own steps (not the agent's interceptors).

Full guide with recipes: [docs/harness.md](docs/harness.md) · site article: [The NanoAgent Harness](https://hammrouni.github.io/nanoagentphp/articles/16-harness.html) · working example: [examples/harness.php](examples/harness.php).

## 📂 Examples

The `examples/` directory has runnable demos (open `examples/index.php` in a browser or run any file with `php`):

| Example | Description |
| --- | --- |
| **[Basic Usage](examples/basic.php)** | Agent init, a custom tool, and a task with context. |
| **[Chat](examples/chat.php)** | Stateful conversation loop using PHP sessions. |
| **[Memory Chat](examples/memory_chat.php)** | Persistent history with a pluggable memory driver. |
| **[Structured Output](examples/structured_output.php)** | Extract JSON from unstructured text. |
| **[Knowledge Base](examples/knowledge_base_search.php)** | RAG: ask questions against private documents. |
| **[Streaming](examples/streaming.php)** | Real-time token streaming (SSE). |
| **[SSE Framing](examples/sse_framing.php)** | Typed `token` / `tool` / `done` events from `streamSSE()` with a JS consumer. |
| **[Agent Chain](examples/agent_chain.php)** | Multi-agent workflow (Researcher feeds Writer), via `Orchestrator::run()`. |
| **[Multi-Tool](examples/multi_tool_workflow.php)** | Orchestrate several tools for one request. |
| **[MCP Tools](examples/mcp_tools.php)** | Discover a remote MCP server's tools and allowlist which ones to register. |
| **[Multi-Provider](examples/multi_provider.php)** | Switch providers programmatically. |
| **[API Integration](examples/api_integration.php)** | Fetch data from external APIs. |
| **[Advanced Tools](examples/advanced_tools.php)** | Multi-step tool use with simulated DB state. |
| **[Cost Accounting](examples/cost_accounting_demo.php)** | Chat that shows the tokens and cost of every answer and a running total; enter your model's price if it is not in the rate table. CLI version: [cost_accounting.php](examples/cost_accounting.php). |
| **[Guardrails](examples/guardrails.php)** | File assistant on a sandbox: dangerous tools stop-listed, arguments validated against JSON Schema; toggle the guards to compare. |
| **[Middleware](examples/middleware.php)** | Support assistant behind a toggleable middleware stack (PII scrub, logging, file cache, session budget, fallback, retry, rate limit) with a simulated outage and a custom interceptor. |
| **[Governance](examples/governance.php)** | Docs agent with roles: policy decisions per tool call, a two-step human approval, and a hash-chained audit log with tamper check. |
| **[Multi-Tenant](examples/multi_tenant.php)** | Two tenants chat on one shared `FileMemory` store and the same session id without seeing each other; `LoopLimits` stops a runaway device-ping loop. |
| **[Harness](examples/harness.php)** | Plant assistant: plugin-loaded tool, history trimmed to a token budget with pinned notes, loop limits and a trace of every run. |

## Supported Providers

Every provider below is covered by the automated test suite (see the CI badge). Groq has also been verified against the real API.

* Groq
* OpenAI
* OpenRouter
* DeepSeek
* Anthropic - experimental. Built separately from the others, not yet verified against the real API, and streaming isn't fully wired up yet.
* **Any OpenAI-compatible endpoint** - including a **local** model server, via `base_url`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for the full release history.

## License

[MIT](LICENSE)

## Author

**Khaled Hammrouni** - Technical PM & Software Architect, working in Industry 4.0 / industrial IoT with local-first AI tooling.

* [Personal site / project docs](https://hammrouni.github.io/nanoagentphp/)
* [More open-source projects](https://github.com/hammrouni)
* [Writing: *Why I Keep Coming Back to PHP (Even for AI Agents)*](https://dev.to/khaled_hammrouni_bc97ab98/why-i-keep-coming-back-to-php-even-for-ai-agents-39g2) · [LinkedIn article](https://www.linkedin.com/pulse/why-i-keep-coming-back-php-even-ai-agents-khaled-hammrouni-dj53f)
