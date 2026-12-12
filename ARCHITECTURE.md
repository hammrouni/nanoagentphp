# Architecture Documentation

## Overview

NanoAgent PHP is a modular framework designed to build autonomous AI agents capable of executing tasks, using tools, and streaming responses in real-time. It abstracts the underlying Large Language Model (LLM) providers, allowing seamless switching between services like OpenAI, Groq, Anthropic, DeepSeek, and OpenRouter.

The framework is designed to be lightweight and standalone, with a custom autoloader that removes the strict dependency on Composer for basic usage, making it easy to integrate into any PHP project.

## Core Components

### 1. Agent (`NanoAgent\Agent`)
The central orchestrator of the framework.
-   **Responsibilities**:
    -   Manages conversation history and context.
    -   Registers and stores available `Tools`.
    -   Constructs the full system prompt using `ContextBuilder`.
    -   Handles the interaction loop: processing user messages, invoking the `Provider`, executing `Tool` calls, and returning the final response.
    -   **Streaming**: Supports real-time token streaming via the `stream()` method.
    -   **Events**: Triggers events (start, end, tool execution, `usage`) via a registered callback (`setEventHandler`).
    -   **Typed streaming**: `streamSSE()` yields `StreamEvent` objects (token, tool, done) for SSE framing.
    -   **Usage**: Records a `UsageEntry` per provider response and keeps a `SessionUsage` roll-up (`usage()`).
    -   **Middleware**: Runs provider calls and tool batches through registered `Interceptor`s.
    -   **Governance**: Optional policy interceptor, guardrail, audit log, run context and loop limits.
-   **Configuration**: Initialized with an LLM configuration (Provider/Model), a System Prompt, and a list of Tools.

### 2. Task (`NanoAgent\Task`)
A high-level abstraction for a specific unit of work.
-   **Responsibilities**:
    -   Wraps an `Agent` instance.
    -   Accumulates specific context required for the task (e.g., project details, specific data).
    -   Triggers execution via `execute($goal)`, which constructs the final prompt and delegates to the Agent.

### 3. Provider (`NanoAgent\Contracts\Provider`)
The interface layer between the Agent and external LLM APIs.
-   **Contract**: 
    -   `send(array $messages, array $tools): array`
    -   `stream(array $messages, callable $onToken, array $tools): array`
-   **Implementations**:
    -   `Groq`: Connects to Groq API.
    -   `OpenAI`: Connects to OpenAI API.
    -   `Anthropic`: Connects to Anthropic API (Claude).
    -   `DeepSeek`: Connects to DeepSeek API.
    -   `OpenRouter`: Connects to OpenRouter API.
    -   `MockProvider`: For testing purposes.
-   **Role**: Handles authentication, request formatting, and response parsing (standardizing content and tool calls).

### 4. Tool (`NanoAgent\Contracts\Tool`)
Represents an executable function that the AI can invoke.
-   **Contract**: `execute(array $arguments): mixed`, `toArray(): array` (JSON Schema).
-   **Implementation**: `FunctionTool` is a generic implementation that accepts a PHP callable.

### 5. Memory (`NanoAgent\Contracts\Memory`)
Persists conversation history between stateless PHP requests.
-   **Contract**: `load(string $sessionId): array`, `save(string $sessionId, array $history): void`, `clear(string $sessionId): void`.
-   **Wiring**: `Agent::setMemory($memory, $sessionId)` loads the stored history. The Agent saves after each completed `chat()`/`stream()` call and on `setHistory()`; `clearHistory()` also clears storage. Turns that throw are not saved.
-   **Implementations**:
    -   `ArrayMemory`: In-process only, for tests and long-running workers.
    -   `FileMemory`: One JSON file per session (hashed file names, atomic rename).
    -   `PdoMemory`: SQL table via PDO, with native upserts for SQLite, MySQL and PostgreSQL.

### 6. Utilities
-   **`ContextBuilder`**: Merges system prompts with dynamic context variables.
-   **`HttpClient`**: A lightweight wrapper for `curl` requests, handling headers and JSON payloads for API calls.

### 7. Interceptors (`NanoAgent\Contracts\Interceptor`)
Middleware around provider calls and tool execution, registered with `Agent::middleware()`.
-   **Contract**: `onSend($messages, $tools, $next)`, `onStream($messages, $onToken, $tools, $next)`, `onRunToolCalls($toolCalls, $next)`.
-   **Order**: first registered = outermost. `$next()` continues with the same arguments; `$next(...$args)` replaces them downstream.
-   **Implementations**: `RetryInterceptor` (backoff on `ProviderException`), `FallbackInterceptor` (backup providers in order), `RateLimitInterceptor` (sliding-window request/token limit, waits or throws 429), `ResponseCacheInterceptor` (answers repeated requests from an in-memory or PSR-16 store, `ArrayResponseCache` by default), `BudgetStopInterceptor` (token/cost cap, priced by a `RateTable` or a flat rate), `PiiScrubInterceptor` (regex redaction), `LoggingInterceptor` (PSR-3 or callable), and `Governance\PolicyInterceptor` (installed by `setGovernance()`, always outermost).
-   **Response tags**: an interceptor may add `model` / `provider` (set by `FallbackInterceptor`) or `cached` (set by `ResponseCacheInterceptor`, with zero `usage`) to a provider response. `Agent` prices usage with the response's `model` when present.

### 8. Guardrail (`NanoAgent\Guardrail`)
Checks a tool call at the execution boundary, after policy and before `execute()`.
-   `Guardrail`: immutable config - stop list and/or JSON Schema argument validation (`alsoBlocking()`, `alsoValidating()` combine them).
-   `JsonSchemaValidator`: dependency-free validator for the schema subset tools use (type, enum, required, properties, additionalProperties, items, min/maxLength, pattern, minimum/maximum).
-   `GuardResult`: structured refusal fed back to the model as the tool result.

### 9. Governance (`NanoAgent\Governance`)
-   `Policy` / `PolicyEngine`: rule engine loaded from JSON (`policy.json`), first match wins, deny-by-default for write and unclassified tools. Effects: `allow`, `deny`, `require-approval`.
-   `ApprovalService`: block-and-callback human approval for `require-approval` decisions.
-   `AuditLog`: append-only, SHA-256 hash-chained log of decisions, approvals and denials; `verify()` / `export()`.
-   `PolicyInterceptor`: evaluates every call in a tool batch, appends a `tool_denied` result for refused calls and forwards only allowed ones.

### 10. Usage (`NanoAgent\Usage`)
-   `UsageNormalizer`: maps OpenAI and Anthropic usage payloads to `prompt_tokens` / `completion_tokens` / `total_tokens` (zero when absent, never invented).
-   `UsageEntry`: immutable per-response record. `SessionUsage`: roll-up. `RateTable`: editable USD per 1K tokens per model.

### 11. Run context and tenancy
-   `Agent::setRunContext()` sets tenant, session, run, trace and principal (roles, groups). These feed the policy context and the audit log.
-   `Memory\TenantScopedMemory` wraps any driver and stores under a hashed `tenant:…:session:…` key. The Agent wraps the attached driver automatically once a tenant is set, re-scopes it on a tenant change and reloads history from the scoped key.
-   `Harness\Context\LoopLimits`: caps iterations, provider calls, tool calls and wall-clock time per `chat()`/`stream()`/`streamSSE()` call.

### 12. Orchestration, embeddings and harness
-   `Orchestrator::run($agents, $goal, $options)`: sequential multi-agent chain; each output feeds the next agent.
-   `Embedding\EmbedderInterface`, `OpenAIEmbedder`, `CosineSimilarityIndex`: embeddings from any OpenAI-compatible endpoint and in-memory top-K search.
-   `Harness\*` (experimental, not wired into `Agent`): `ReplayProvider` (scripted responses for tests), `DefaultContextAssembler` (input validation and deterministic token-budget trimming), `Trace`, `PluginKernel` (manifest-based plugins with dependency order) and `MiddlewarePipeline`. See [docs/harness.md](docs/harness.md).

## Data Flow

### Standard Chat Flow
1.  **Initialization**: User creates an `Agent` with specific LLM config.
2.  **Context**: User adds context (e.g. `addContext('User', '...')`).
3.  **Execution**: User calls `$agent->chat("Message")`.
4.  **Prompt Assembly**: Agent combines System Prompt + Context + History.
5.  **LLM Request**: Agent sends the conversation to the `Provider` through the interceptor chain, then records usage.
6.  **Tool Loop** (if applicable):
    -   LLM may return a "tool_call".
    -   Loop limits are checked; the batch passes the interceptor chain (policy first, if configured).
    -   Guardrail checks (stop list, argument schema) run per call.
    -   Agent executes the corresponding PHP function.
    -   Result (or structured refusal) is fed back to the LLM.
7.  **Response**: Final text answer is returned to the User.

### Streaming Flow
1.  **Execution**: User calls `$agent->stream("Message", $callback)`.
2.  **Streaming**: The `Provider` opens a stream to the API.
3.  **Token Delivery**: As the LLM generates tokens, the `$callback` is invoked immediately (e.g., for Server-Sent Events).
4.  **Completion**: The full response is aggregated and stored in history.

`streamSSE()` follows the same loop but yields `StreamEvent`s; tokens of a provider round are yielded once that round returns. See [docs/sse-framing.md](docs/sse-framing.md).

## Directory Structure

```text
NanoAgent/
├── Agent.php           # Core Agent class (Chat, Stream, Tool logic)
├── Orchestrator.php    # Sequential multi-agent chains
├── StreamEvent.php     # Typed events for streamSSE()
├── Task.php            # Task abstraction
├── autoloader.php      # Custom autoloader for standalone usage
├── config.php          # Default configuration loading
├── Contracts/          # Interfaces (Provider, Tool, Memory, Interceptor)
├── Embedding/          # Embedders and in-memory vector index
├── Events/             # ActivityLogger
├── Governance/         # Policy engine, approvals, audit log, policy interceptor
├── Guardrail/          # Stop list and JSON Schema argument validation
├── Harness/            # Experimental runtime building blocks (context, plugins, trace, replay)
├── Interceptors/       # Middleware: retry, fallback, rate limit, cache, budget, PII scrub, logging
├── Memory/             # History storage drivers (Array, File, PDO, TenantScoped)
├── Providers/          # API Implementations (Groq, OpenAI, Anthropic, etc.)
├── Tools/              # Tool implementations (FunctionTool, McpTool)
├── Usage/              # Token usage normalization, rate table, session roll-up
├── Utils/              # Helpers (ContextBuilder, HttpClient)
└── Exceptions/         # Custom exceptions
```

## Setup & Integration

The framework handles its own loading via `NanoAgent/autoloader.php`. This allows it to be dropped into any project without requiring a Composer build step, although it remains compatible with PSR-4 structure if Composer is preferred.
