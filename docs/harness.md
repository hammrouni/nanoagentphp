# The Harness: building blocks around the agent loop

`NanoAgent\Harness` is a set of small, standalone pieces for the work that sits *around* an agent: validating who a run is for, fitting history into a token budget, loading extensions, recording what happened, and testing all of it without a network.

`Agent` is the loop (prompt → provider → tools → answer). The harness is the bench you put that loop on.

> **Status: experimental.** Only `LoopLimits` is used by `Agent` today. The other pieces are complete and tested, but you wire them in yourself (recipes below), and their API may change before 1.0.

- [When to use it](#when-to-use-it)
- [The pieces at a glance](#the-pieces-at-a-glance)
- [RunContext and DefaultContextAssembler](#runcontext-and-defaultcontextassembler)
- [LoopLimits](#looplimits)
- [ReplayProvider](#replayprovider)
- [Trace](#trace)
- [PluginKernel](#pluginkernel)
- [MiddlewarePipeline](#middlewarepipeline)
- [Putting it together](#putting-it-together)
- [Limits and known gaps](#limits-and-known-gaps)

## When to use it

| You need to… | Use |
| --- | --- |
| Turn raw request input (tenant, session, user, roles, budget) into one validated object | `DefaultContextAssembler::assemble()` → `RunContext` |
| Fit a long conversation into a token budget without breaking tool exchanges | `DefaultContextAssembler::build()` |
| Stop runaway loops by tool calls or wall-clock time | `LoopLimits` + `Agent::setLoopLimits()` |
| Test an agent deterministically, offline, and assert on what it sent | `ReplayProvider` |
| Keep a structured, correlated record of one run | `Trace` |
| Let teams ship tools and services as drop-in folders | `PluginKernel` |
| Wrap arbitrary steps of your own pipeline | `MiddlewarePipeline` |

If you only need one agent answering one user, you need none of this. It pays off when you serve several tenants, run agents in workers, or want CI tests that never call an API.

## The pieces at a glance

```
 request input ──► DefaultContextAssembler ──► RunContext ─┐
                     (validate, trim to budget)            │
                                                           ▼
 plugins/ ──► PluginKernel ──► tools, services ──►  Agent  ◄── LoopLimits
                                                     │  ▲
                                   events ──► Trace ◄┘  └── ReplayProvider (tests)
```

| Class | Namespace | Role |
| --- | --- | --- |
| `RunContext` | `Harness\Context` | Immutable value: tenant, session, run, trace, user, roles, groups, budget, deadline, context data |
| `ContextAssembler` / `DefaultContextAssembler` | `Harness\Context` | Validates input into a `RunContext`; deterministic token-budget trimming |
| `LoopLimits` | `Harness\Context` | Caps on iterations, provider calls, tool calls and a deadline |
| `ReplayProvider` | `Harness\Provider` | A `Provider` that returns scripted responses and records requests |
| `Trace` | `Harness\Trace` | Ordered events stamped with run identity and principal |
| `PluginKernel`, `PluginManifest`, `Plugin` | `Harness\Plugin` | Manifest-based plugin loading with dependency order |
| `MiddlewarePipeline`, `Middleware` | `Harness\Middleware` | Generic onion-style middleware chain |

## RunContext and DefaultContextAssembler

`assemble()` takes the loose array you get from a request, queue message or job, and returns a validated `RunContext`. Wrong input fails loudly with `InvalidArgumentException`; nothing is guessed except ids you did not supply.

```php
use NanoAgent\Harness\Context\DefaultContextAssembler;

$assembler = new DefaultContextAssembler();
$run = $assembler->assemble([
    'tenantId'  => 'acme',              // required (alias: tenant_id), trimmed, never blank
    'sessionId' => 'chat-42',           // required (alias: session_id), trimmed, never blank
    'userId'    => 'user-7',            // optional, default 'anonymous'
    'runId'     => null,                // optional, generated when absent
    'traceId'   => $requestId,          // optional, defaults to runId
    'roles'     => ['operator'],        // or 'role' => 'operator'; merged with principal.roles
    'groups'    => ['line-3'],
    'budget'    => ['maxTokens' => 2000],   // also max_tokens, tokens, tokenBudget, token_budget
    'deadline'  => time() + 30,         // int|null
    'prompt'    => 'You are a plant assistant.',
    'messages'  => $history,
]);

$run->tenantId;                          // 'acme'
$run->contextData['prompt'];             // prompt, trimmed to budget
$run->contextData['messages'];           // history, trimmed to what the prompt left
$run->contextData['token_estimate'];     // prompt + messages, <= 2000
```

### How trimming works

Token counts are a deterministic estimate (`ceil(characters / 4)`), not a tokenizer: use a safety margin below the model's real limit.

When a budget is given, **the prompt and the messages share it**. The prompt is built first (system text kept, context-data segments dropped oldest-first if needed); the messages get what is left.

Messages are then trimmed by these rules:

1. Within budget: returned unchanged.
2. Otherwise messages are dropped **oldest first**, keeping the order of the rest.
3. **Critical messages are never dropped**: `role: system`, or `critical: true` / `pinned: true` (also inside `metadata`).
4. **Tool exchanges move as one unit**: an assistant message with `tool_calls` and the `tool` results answering it are dropped together. Providers reject a tool result whose request is gone, so trimming never produces that.
5. If critical messages alone are still too big, their content is shortened from the end (non-system first) with a ` [...trimmed]` marker.
6. Same input and budget, same output. Always.

You can call the trimmer directly too:

```php
$messages = $assembler->build($agent->getHistory(), 1500);
$tokens   = $assembler->estimateMessagesTokens($messages);
```

## LoopLimits

The one piece `Agent` already uses. It complements `setMaxIterations()` with caps on tool calls and time:

```php
use NanoAgent\Harness\Context\LoopLimits;

$agent->setLoopLimits(new LoopLimits(
    maxIterations: 6,          // provider rounds per chat()/stream()/streamSSE() call
    maxProviderCalls: 6,
    maxToolCalls: 10,
    deadline: microtime(true) + 20,   // absolute Unix time, float
));
```

Counters reset at the start of each call. When a cap trips, `AgentException` says which one, for example `Loop limits exceeded. Iterations 4/6, provider calls 4/6, tool calls 11/10`. The failed turn is not saved to memory. If both `setMaxIterations()` and `LoopLimits::maxIterations` are set, the lower one wins.

## ReplayProvider

A `Provider` for tests. It returns your scripted responses in order and records every request, so you can test the agent loop, tools, guardrails, policy and memory with no network and no API key.

```php
use NanoAgent\Harness\Provider\ReplayProvider;

$provider = new ReplayProvider([
    ['content' => '', 'tool_calls' => [[
        'id' => 'c1', 'type' => 'function',
        'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Lyon"}'],
    ]]],
    ['content' => 'It is sunny in Lyon.'],
]);

$agent = new Agent($provider, 'You are helpful.', [$weatherTool]);
$this->assertSame('It is sunny in Lyon.', $agent->chat('Weather in Lyon?'));

$requests = $provider->getRequests();          // ['messages' => ..., 'tools' => ...] per call
$this->assertCount(2, $requests);
$lastSent = $requests[1]['messages'][array_key_last($requests[1]['messages'])];
$this->assertSame('tool', $lastSent['role']);   // the tool result went back to the model
```

- Running out of responses throws `RuntimeException('No more responses for replay.')`: an unexpected extra round fails the test instead of hanging.
- `stream()` emits the scripted `content` one UTF-8 character at a time, then returns the full response.
- Responses can carry `usage` to exercise cost accounting and `BudgetStopInterceptor`.

`MockProvider` (in `NanoAgent\Providers`) is similar but returns a default reply when the queue is empty; prefer `ReplayProvider` when an extra call should be a failure.

## Trace

An ordered list of events for one run. Every event carries the same identity (trace, tenant, session, run) and principal, so you can join traces with audit-log entries and application logs.

```php
use NanoAgent\Harness\Trace\Trace;

$trace = new Trace('acme', 'chat-42', $runId, $traceId, 'user-7', ['operator']);
$trace->record('tool.execute', ['name' => 'get_weather']);

$trace->getEvents();
// [['traceId' => ..., 'tenantId' => 'acme', 'sessionId' => 'chat-42', 'runId' => ...,
//   'type' => 'tool.execute', 'data' => [...], 'timestamp' => 1765..., 'principal' => [...]]]
```

`Agent` does not write to a `Trace` by itself; connect it through the event handler (see [Putting it together](#putting-it-together)). Events are kept in memory; export them with `getEvents()` to your log store.

## PluginKernel

Load extensions from folders. Each plugin is a directory with a `plugin.json` manifest and a PHP entrypoint:

```
plugins/
└── weather/
    ├── plugin.json
    └── plugin.php
```

```json
{
  "name": "weather",
  "version": "1.0.0",
  "provides": ["tools.weather"],
  "requires": [],
  "capabilities": ["network"],
  "entrypoint": "plugin.php"
}
```

`name`, `version`, `provides`, `requires` and `capabilities` are required; `entrypoint` defaults to `plugin.php`. The entrypoint returns either an array of named services or a `Plugin` instance:

```php
<?php // plugins/weather/plugin.php
use NanoAgent\Tools\FunctionTool;

return [
    'tool.get_weather' => new FunctionTool(
        'get_weather',
        'Current weather for a city',
        ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
        fn(array $args) => "Sunny in {$args['city']}"
    ),
];
```

```php
use NanoAgent\Harness\Plugin\PluginKernel;

$kernel = new PluginKernel();
$kernel->register($corePlugin);                         // in-code plugins still work
$kernel->loadFromDirectory(__DIR__ . '/plugins', [
    'disabled' => ['legacy'],                           // or 'enabled' => ['a', 'b'] (allowlist)
]);                                                     // or 'plugins' => ['x' => ['enabled' => false]]

$kernel->getService('tool.get_weather');
```

What the kernel guarantees:

- **Load order** follows `requires` → `provides` (or plugin names), topologically sorted, alphabetical on ties. The same folder always loads in the same order.
- **Fails loudly** on a missing dependency, a dependency cycle (the message names the cycle), duplicate names, duplicate providers, or duplicate service names.
- **All or nothing**: names, services and entrypoint paths are checked before any plugin is registered; if anything fails, nothing is registered. (An entrypoint that already ran keeps its own side effects.)
- **Entrypoints stay inside their folder**: absolute paths, `..` and symlinks escaping the folder are refused before anything runs.
- Folder plugins may `require` plugins registered in code with `register()`.

> **Security:** plugin entrypoints are PHP code that runs with your app's privileges. Only point `loadFromDirectory()` at a folder you control, never at uploads.

## MiddlewarePipeline

A generic onion for your own steps (request handling, job processing, anything with a "context"):

```php
use NanoAgent\Harness\Middleware\{Middleware, MiddlewarePipeline};

$pipeline = new MiddlewarePipeline();
$pipeline->add(new class implements Middleware {
    public function handle(mixed $context, callable $next): mixed
    {
        $context['steps'][] = 'auth';
        return $next($context);
    }
});

$result = $pipeline->process(['steps' => []], fn(array $ctx) => $ctx['steps']);   // ['auth']
```

First added runs first (outermost). This is **not** the agent's middleware: to wrap provider calls and tool batches, use `Agent::middleware()` with `NanoAgent\Contracts\Interceptor` (retry, fallback, rate limit, cache, budget stop, PII scrub, logging).

## Putting it together

One request, end to end: plugins provide tools, the assembler validates and trims, the agent runs under limits, the trace records it. [`examples/harness.php`](../examples/harness.php) does exactly this for every message of a small chat app, against your configured provider. In tests, pass a `ReplayProvider` instead.

```php
use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Harness\Context\{DefaultContextAssembler, LoopLimits};
use NanoAgent\Harness\Plugin\PluginKernel;
use NanoAgent\Harness\Trace\Trace;

// 1. Tools from plugins
$kernel = new PluginKernel();
$kernel->loadFromDirectory(__DIR__ . '/plugins');
$tools = [];
foreach ($kernel->getPlugins() as $plugin) {
    foreach ($plugin->services() as $name => $service) {
        if (str_starts_with($name, 'tool.') && $service instanceof Tool) {
            $tools[] = $service;
        }
    }
}

// 2. Validated, budgeted run
$run = (new DefaultContextAssembler())->assemble([
    'tenantId' => $tenant, 'sessionId' => $session, 'userId' => $user, 'roles' => ['operator'],
    'budget' => ['maxTokens' => 2000],
    'prompt' => 'You are a plant assistant.',
    'messages' => $storedHistory,
]);

// 3. Agent scoped to the run
$agent = new Agent($provider, $run->contextData['prompt'], $tools);
$agent->setRunContext($run->tenantId, $run->sessionId, $run->runId, $run->traceId, $run->roles, $run->groups, $run->userId);
$agent->setHistory($run->contextData['messages']);
$agent->setLoopLimits(new LoopLimits(maxIterations: 6, maxToolCalls: 10, deadline: microtime(true) + 20));

// 4. Trace every agent event
$trace = new Trace($run->tenantId, $run->sessionId, $run->runId, $run->traceId, $run->userId, $run->roles);
$agent->setEventHandler(function (string $event, mixed $data) use ($trace): void {
    $trace->record($event, is_array($data) ? $data : ['value' => is_object($data) ? get_class($data) : $data]);
});

echo $agent->chat($question);
// trace types: message.user, request.start, request.end, usage, tool.execute, tool.result, ...
```

Add `setGovernance()` and `setAuditLog()` (see the README) and the same run id ties the trace, the audit log and the memory key together.

## Limits and known gaps

- **Experimental API.** Names and signatures may change before 1.0.
- **Not wired into `Agent`** except `LoopLimits`. The agent does not trim history, write traces or load plugins on its own.
- **Token counts are estimates** (`characters / 4`). Leave headroom under the model's real context window.
- **Two middleware systems**: `Agent::middleware()` (interceptors around provider and tool calls) and `MiddlewarePipeline` (generic). Use the first for anything inside the agent loop.
- **Deadline types differ**: `RunContext::$deadline` is whole seconds (`int`), `LoopLimits` takes a `float` from `microtime(true)`.
- **Generated ids use `uniqid()`**; pass your own `runId`/`traceId` (for example from your request id) when ids must be unique across workers.
- `Trace` and `RunContext` live in memory only; persist what you need.
