<?php

declare(strict_types=1);

namespace NanoAgent;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Contracts\Memory;
use NanoAgent\Contracts\Provider;
use NanoAgent\Guardrail\Guardrail;
use NanoAgent\Guardrail\GuardResult;
use NanoAgent\Guardrail\JsonSchemaValidator;

use NanoAgent\Usage\RateTable;
use NanoAgent\Harness\Context\LoopLimits;
use NanoAgent\Usage\SessionUsage;
use NanoAgent\Usage\UsageEntry;
use NanoAgent\Usage\UsageNormalizer;
use NanoAgent\Utils\ContextBuilder;

/**
 * The main Agent class responsible for managing conversation history,
 * resolving AI providers, and handling the core interaction loop including tool execution.
 */
class Agent
{
    /**
     * Library Version
     */
    public const VERSION = '0.7.0';

    /** @var array<array{role: string, content: string, tool_calls?: array}> Internal storage for the conversation's message history. */
    private array $history = [];

    /** @var array<string, string> Key-value pairs of context strings to be injected into the system prompt. */
    private array $context = [];

    /** @var array<string, \NanoAgent\Contracts\Tool> Map of tool names to their respective Tool instances. */
    private array $tools = [];

    /**
     * @var array<string, array{client: \NanoAgent\Mcp\McpClient, tool: array}>
     * Raw tools discovered from MCP servers, kept so re-registering a server can
     * reconcile its tools without hitting the network again.
     */
    private array $mcpTools = [];

    /** @var callable|null An optional callback for monitoring agent events (logging, debugging). */
    private $onEvent = null;

    /** @var Provider The backend AI provider instance (e.g., OpenAI, Groq) resolved for this agent. */
    private Provider $provider;

    /** @var array The configuration parameters used for the LLM. */
    private array $llmConfig = [];

    /** @var int Maximum number of tool-calling round-trips allowed within a single chat() call. */
    private int $maxIterations = 10;

    /** @var \NanoAgent\Governance\Policy|null Governance policy for this agent. */
    private ?\NanoAgent\Governance\Policy $policy = null;

    /** @var \NanoAgent\Governance\ApprovalService|null Approval service for governance. */
    private ?\NanoAgent\Governance\ApprovalService $approvalService = null;

    /** @var \NanoAgent\Governance\AuditLog|null Optional hash-chained audit log. */
    private ?\NanoAgent\Governance\AuditLog $auditLog = null;

    /** @var \NanoAgent\Governance\PolicyInterceptor|null Installed G1 policy interceptor. */
    private ?\NanoAgent\Governance\PolicyInterceptor $policyInterceptor = null;

    /**
     * Set the governance policy and approval service for the agent.
     *
     * Installs a G1 PolicyInterceptor at the beforeTool (runToolCalls) path so
     * every tool call is evaluated by the rule engine. Existing governance is
     * replaced.
     */
    public function setGovernance(\NanoAgent\Governance\Policy $policy, \NanoAgent\Governance\ApprovalService $approvalService): void
    {
        $this->policy = $policy;
        $this->approvalService = $approvalService;
        $this->installPolicyInterceptor();
    }

    /**
     * Attach a hash-chained audit log. Policy decisions, approvals, and denials
     * are recorded when governance is configured.
     */
    public function setAuditLog(\NanoAgent\Governance\AuditLog $auditLog): void
    {
        $this->auditLog = $auditLog;
    }

    public function getAuditLog(): ?\NanoAgent\Governance\AuditLog
    {
        return $this->auditLog;
    }

    private function installPolicyInterceptor(): void
    {
        if ($this->policyInterceptor !== null) {
            $this->middlewares = array_values(array_filter(
                $this->middlewares,
                fn($m) => $m !== $this->policyInterceptor
            ));
            $this->policyInterceptor = null;
        }

        if ($this->policy === null) {
            return;
        }

        $this->policyInterceptor = new \NanoAgent\Governance\PolicyInterceptor(
            $this->policy,
            $this->approvalService,
            fn() => $this->auditLog,
            fn() => $this->governanceContext(),
            fn(string $toolCallId, string $name, string $content) => $this->appendToolResult($toolCallId, $name, $content)
        );

        // Policy must evaluate before other interceptors can observe/modify tool calls.
        array_unshift($this->middlewares, $this->policyInterceptor);
    }

    /**
     * Configure tenant/session/run/trace/principal identity for G9 isolation and governance context.
     *
     * When a non-TenantScopedMemory is attached, it is wrapped in TenantScopedMemory
     * so memory access is isolated by tenant. TenantScopedMemory instances are
     * respected as-is.
     *
     * @param string[] $roles Principal roles for policy evaluation (H2/G1).
     * @param string[] $groups Principal groups for policy evaluation (H2/G1).
     */
    public function setRunContext(
        string $tenantId,
        string $sessionId,
        ?string $runId = null,
        ?string $traceId = null,
        array $roles = ['user'],
        array $groups = [],
        string $principalId = ''
    ): void {
        $tenantId = trim($tenantId);
        $sessionId = trim($sessionId);
        if ($tenantId === '') {
            throw new \InvalidArgumentException('tenantId must not be empty.');
        }
        if ($sessionId === '') {
            throw new \InvalidArgumentException('sessionId must not be empty.');
        }

        $this->tenantId = $tenantId;
        $this->sessionId = $sessionId;
        $this->runId = $runId !== null && trim($runId) !== '' ? $runId : uniqid('run_', true);
        $this->traceId = $traceId !== null && trim($traceId) !== '' ? $traceId : $this->runId;
        $this->principalId = trim($principalId);
        $this->principalRoles = array_values(array_filter($roles, static fn($r): bool => is_string($r) && trim($r) !== ''));
        $this->principalGroups = array_values(array_filter($groups, static fn($g): bool => is_string($g) && trim($g) !== ''));
        if ($this->principalRoles === []) {
            $this->principalRoles = ['user'];
        }

        if ($this->memory !== null) {
            // Re-scope a store this Agent wrapped itself (it may have been wrapped for
            // a previous tenant); a TenantScopedMemory the caller passed in is kept.
            if ($this->unscopedMemory !== null) {
                $this->memory = new \NanoAgent\Memory\TenantScopedMemory($this->unscopedMemory, $this->tenantId);
            }
            // The history in RAM was loaded under the previous tenant/session key;
            // reload it so the next save cannot overwrite this tenant's session.
            $this->history = $this->memory->load($this->sessionId);
            $this->log('memory.load', ['session_id' => $this->sessionId, 'messages' => count($this->history)]);
        }
    }

    public function getTenantId(): ?string
    {
        return $this->tenantId;
    }

    public function getRunId(): ?string
    {
        return $this->runId;
    }

    public function getTraceId(): ?string
    {
        return $this->traceId;
    }

    /**
     * @return array<string, mixed>
     */
    private function governanceContext(): array
    {
        $sessionId = $this->sessionId ?? '';
        $runId = $this->runId ?? ($sessionId !== '' ? $sessionId : 'default-run');
        $traceId = $this->traceId ?? $runId;
        $tenantId = $this->tenantId ?? 'default';
        $roles = $this->principalRoles !== [] ? $this->principalRoles : ['user'];
        $groups = $this->principalGroups;
        $role = $roles[0] ?? 'user';

        return [
            'tenant_id' => $tenantId,
            'tenantId' => $tenantId,
            'session_id' => $sessionId,
            'sessionId' => $sessionId,
            'run_id' => $runId,
            'runId' => $runId,
            'trace_id' => $traceId,
            'traceId' => $traceId,
            'role' => $role,
            'roles' => $roles,
            'groups' => $groups,
            'principal' => [
                'id' => $this->principalId,
                'role' => $role,
                'roles' => $roles,
                'groups' => $groups,
            ],
            'ctx' => [
                'tenant_id' => $tenantId,
                'tenantId' => $tenantId,
                'session_id' => $sessionId,
                'sessionId' => $sessionId,
                'run_id' => $runId,
                'runId' => $runId,
                'trace_id' => $traceId,
                'traceId' => $traceId,
                'principal_id' => $this->principalId,
            ],
        ];
    }

    private function appendToolResult(string $toolCallId, string $name, string $content): void
    {
        $this->history[] = [
            'role' => 'tool',
            'tool_call_id' => $toolCallId,
            'name' => $name,
            'content' => $content,
        ];
        $this->log('tool.result', ['name' => $name, 'output' => $content]);
    }

    /** @var Memory|null Optional storage driver that persists history between requests. */
    private ?Memory $memory = null;

    /** @var Memory|null The store passed to setMemory() when this Agent wrapped it in TenantScopedMemory. */
    private ?Memory $unscopedMemory = null;

    /** @var string|null Session id the history is stored under in $memory. */
    private ?string $sessionId = null;

    /** @var string|null Tenant id for G9 isolation and governance context. */
    private ?string $tenantId = null;

    /** @var string|null Run id for trace/governance context. */
    private ?string $runId = null;

    /** @var string|null Trace id for trace/governance context. */
    private ?string $traceId = null;

    /** @var string Principal identifier for governance/audit context. */
    private string $principalId = '';

    /** @var string[] Principal roles for policy evaluation. */
    private array $principalRoles = ['user'];

    /** @var string[] Principal groups for policy evaluation. */
    private array $principalGroups = [];

    /** @var Interceptor[] Registered middleware interceptors, in execution order (first = outermost). */
    private array $middlewares = [];

    /** @var Guardrail|null Optional guardrail (stop list + argument schema validation). Null = no guardrails. */
    private ?Guardrail $guard = null;

    /** @var LoopLimits|null Harness loop limits for governance. */
    private ?LoopLimits $loopLimits = null;

    /**
     * Set optional harness loop limits. If provided, the Agent loop checks these
     * caps before each iteration.
     */
    public function setLoopLimits(LoopLimits $loopLimits): void
    {
        $this->loopLimits = $loopLimits;
    }

    /** @var SessionUsage Running totals for this agent's lifetime; one add() per provider response. */
    private SessionUsage $usage;

    /** @var RateTable Model => USD per 1K tokens, used to price each turn. Editable via rateTable(). */
    private RateTable $rateTable;

    /** @var string|null Cached model name for usage accounting; see model(). */
    private ?string $model = null;

    /** @var string|null Cached short provider label; see providerName(). */
    private ?string $providerName = null;

    /** @var int Number of provider calls made in this chat/stream. */
    private int $providerCalls = 0;

    /** @var int Number of tool calls executed in this chat/stream. */
    private int $toolCallsExecuted = 0;

    /**
     * Agent constructor.
     *
     * @param array|Provider $llm Either configuration for the LLM (should contain 'model'
     *                             and 'api_key'), or a ready-made Provider instance to use
     *                             directly — handy for injecting a MockProvider in tests or
     *                             a custom Provider implementation without going through
     *                             string-based config resolution. See also setProvider().
     * @param string $systemPrompt The base instructions that define the agent's behavior.
     * @param array $tools Initial set of tools to register with the agent.
     * @param RateTable|null $rateTable Optional rate table for cost estimation. Defaults to
     *                                  the built-in table (see RateTable::defaultRates()). Pass an
     *                                  empty `new RateTable([])` to disable cost estimation.
     */
    public function __construct(
        array|Provider $llm = [],
        private string $systemPrompt = '',
        array $tools = [],
        ?RateTable $rateTable = null
    ) {
        $this->usage = new SessionUsage();
        $this->rateTable = $rateTable ?? new RateTable();

        if ($llm instanceof Provider) {
            $this->provider = $llm;
        } else {
            // Automatically attempt to load configuration from the default config.php file if none provided.
            if (empty($llm)) {
                $configPath = __DIR__ . '/config.php';
                if (file_exists($configPath)) {
                    $config = require $configPath;
                    $llm = $config;
                }
            }

            $this->llmConfig = $llm;

            if (isset($llm['max_iterations'])) {
                $this->maxIterations = (int) $llm['max_iterations'];
            }

            $this->provider = self::providerFromConfig($llm);
        }

        foreach ($tools as $tool) {
            $this->registerTool($tool);
        }
    }

    /**
     * Session usage roll-up: token totals and estimated cost across every
     * provider response made by this Agent instance (in-memory, not persisted
     * to the Memory driver).
     *
     * @return SessionUsage
     */
    public function usage(): SessionUsage
    {
        return $this->usage;
    }

    /**
     * The rate table used to estimate cost. Mutate it to add or override model
     * rates at runtime, e.g. `$agent->rateTable()->setRate('my-model', 0.001, 0.002)`.
     *
     * @return RateTable
     */
    public function rateTable(): RateTable
    {
        return $this->rateTable;
    }

    /**
     * Replace the rate table used to estimate cost. Useful when the default
     * table does not cover a provider's models or when rates must come from a
     * different source at runtime.
     *
     * @param RateTable $rateTable
     */
    public function setRateTable(RateTable $rateTable): void
    {
        $this->rateTable = $rateTable;
    }

    /**
     * Reset the session usage roll-up to zero. History and memory are untouched.
     */
    public function resetUsage(): void
    {
        $this->usage = new SessionUsage();
    }

    /**
     * Account one provider response: build a UsageEntry from whatever usage
     * fields the provider supplied (zero when absent), price it, add it to the
     * session roll-up and append it to the activity log.
     *
     * A response may name the model and provider that actually served it
     * ('model' / 'provider' keys, set e.g. by FallbackInterceptor); those win
     * over the Agent's own provider so a fallback is priced at its own rate.
     *
     * @param array $response Standardized provider response; may carry 'usage', 'model' and 'provider' keys.
     */
    private function recordUsage(array $response): void
    {
        $tokens = UsageNormalizer::fromResponse($response['usage'] ?? null);
        $model = is_string($response['model'] ?? null) && $response['model'] !== ''
            ? $response['model']
            : $this->model();
        $provider = is_string($response['provider'] ?? null) && $response['provider'] !== ''
            ? $response['provider']
            : $this->providerName();

        $entry = new UsageEntry(
            promptTokens: $tokens['prompt_tokens'],
            completionTokens: $tokens['completion_tokens'],
            totalTokens: $tokens['total_tokens'],
            estimatedCost: $this->rateTable->estimateCost(
                $model,
                $tokens['prompt_tokens'],
                $tokens['completion_tokens']
            ),
            model: $model,
            provider: $provider,
            timestamp: microtime(true),
        );

        $this->usage->add($entry);
        $this->log('usage', $entry);
    }

    /**
     * Model name for usage accounting. The Provider contract has no model
     * accessor (adding one would break custom implementations), so a directly
     * injected provider is asked through reflection for a `model` property;
     * the built-in providers all declare one. Otherwise the llm config's
     * 'model' key is used, and '' when neither is available (cost 0.0).
     */
    private function model(): string
    {
        if ($this->model !== null) {
            return $this->model;
        }

        $reflection = new \ReflectionClass($this->provider);
        if ($reflection->hasProperty('model')) {
            $property = $reflection->getProperty('model');
            $property->setAccessible(true);
            $value = $property->getValue($this->provider);
            if (is_string($value) && $value !== '') {
                return $this->model = $value;
            }
        }

        $model = $this->llmConfig['model'] ?? '';
        return $this->model = is_string($model) ? $model : '';
    }

    /**
     * Short provider label (e.g. 'OpenAI', 'MockProvider') for usage accounting.
     * Anonymous classes are reported by their parent name, without the file path.
     */
    private function providerName(): string
    {
        if ($this->providerName !== null) {
            return $this->providerName;
        }

        $class = get_class($this->provider);
        // Anonymous classes look like "Parent@anonymous/path/file.php:LINE$ID".
        $at = strpos($class, '@anonymous');
        if ($at !== false) {
            $class = substr($class, 0, $at);
        }
        $pos = strrpos($class, '\\');

        return $this->providerName = $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * Replace the backend Provider after construction.
     *
     * Primarily useful for tests and for swapping providers at runtime
     * (e.g. failing over from one API to another) without rebuilding the Agent.
     *
     * @param Provider $provider
     */
    public function setProvider(Provider $provider): void
    {
        $this->provider = $provider;
        $this->model = null;
        $this->providerName = null;
    }

    /**
     * Override the maximum number of tool-calling iterations per chat() call.
     *
     * Useful when a Provider was injected directly (constructor 'llm' config array
     * wasn't used), since 'max_iterations' is normally read from that array.
     *
     * @param int $maxIterations
     */
    public function setMaxIterations(int $maxIterations): void
    {
        $this->maxIterations = $maxIterations;
    }

    /**
     * Retrieve the current LLM configuration.
     *
     * @return array
     */
    public function getLlmConfig(): array
    {
        return $this->llmConfig;
    }

    /**
     * Retrieve the configured maximum number of tool-calling iterations per chat() call.
     *
     * @return int
     */
    public function getMaxIterations(): int
    {
        return $this->maxIterations;
    }

    /**
     * Register one or more middleware interceptors.
     * 
     * Interceptors are executed in the order they are registered:
     * - First registered = outermost (wraps everything else)
     * - Last registered = innermost (closest to the provider)
     * 
     * This method is chainable and can be called multiple times.
     * 
     * @param Interceptor ...$middlewares Interceptors to register
     * @return $this For method chaining
     * 
     * @example
     * ```php
     * $agent->middleware(
     *     new RetryInterceptor(maxRetries: 3),
     *     new BudgetStopInterceptor(maxTokens: 10000),
     *     new PiiScrubInterceptor([
     *         '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',
     *     ])
     * );
     * ```
     */
    public function middleware(Interceptor ...$middlewares): self
    {
        foreach ($middlewares as $middleware) {
            $this->middlewares[] = $middleware;
        }
        return $this;
    }

    /**
     * Build a Provider from the same config array the constructor accepts.
     *
     * Useful when you need the provider object itself, e.g. a backup for
     * FallbackInterceptor: `new FallbackInterceptor([Agent::providerFromConfig($backupConfig)])`.
     *
     * @param array $llmConfig Configuration map containing 'model' (or 'provider') and 'api_key'.
     *                         An optional 'options' array is forwarded verbatim into every
     *                         request body (e.g. 'temperature', 'max_tokens', 'top_p'). An
     *                         optional 'base_url' overrides the provider's default endpoint
     *                         (e.g. to point at a proxy or self-hosted gateway).
     * @return Provider
     * @throws \RuntimeException If required configuration keys are missing or provider is unsupported.
     */
    public static function providerFromConfig(array $llmConfig): Provider
    {
        if (empty($llmConfig['provider'])) {
             throw new \RuntimeException("Provider must be specified in 'provider' key.");
        }

        $providerName = strtolower($llmConfig['provider']);

        // The mock provider makes no real request, so it has no use for an API key —
        // prefer Agent's Provider-injection constructor for tests over this string form.
        if ($providerName === 'mock') {
            return new \NanoAgent\Providers\MockProvider([]);
        }

        $modelStr = $llmConfig['model'] ?? '';
        $apiKey = $llmConfig['api_key'] ?? '';
        $options = $llmConfig['options'] ?? [];

        if (empty($apiKey)) {
            throw new \RuntimeException("API Key is required in LLM config.");
        }

        $modelName = $modelStr;

        // Named args can't be mixed with a spread in the same call, so combine
        // 'options' and the optional 'base_url' override into one array first.
        $namedArgs = ['options' => $options];
        if (isset($llmConfig['base_url'])) {
            $namedArgs['baseUrl'] = $llmConfig['base_url'];
        }

        return match($providerName) {
            'groq' => new \NanoAgent\Providers\Groq($apiKey, $modelName, ...$namedArgs),
            'openai' => new \NanoAgent\Providers\OpenAI($apiKey, $modelName, ...$namedArgs),
            'anthropic' => new \NanoAgent\Providers\Anthropic($apiKey, $modelName, ...$namedArgs),
            'deepseek' => new \NanoAgent\Providers\DeepSeek($apiKey, $modelName, ...$namedArgs),
            'openrouter' => new \NanoAgent\Providers\OpenRouter($apiKey, $modelName, ...$namedArgs),
            default => throw new \RuntimeException("Unsupported provider: $providerName")
        };
    }

    /**
     * Attach an event handler to listen for internal agent activities.
     *
     * @param callable $callback Expected signature: function(string $event, mixed $data).
     */
    public function setEventHandler(callable $callback): void
    {
        $this->onEvent = $callback;
    }

    /**
     * Enable standard activity logging using the ActivityLogger.
     */
    public function enableActivityLogging(): void
    {
        $this->onEvent = new \NanoAgent\Events\ActivityLogger();
    }

    /**
     * Retrieve logs if standard activity logging is enabled.
     * 
     * @return string[] Unformatted log messages.
     */
    public function getActivityLog(): array
    {
        if ($this->onEvent instanceof \NanoAgent\Events\ActivityLogger) {
            return $this->onEvent->getMessages();
        }
        return [];
    }

    /**
     * The structured events behind getActivityLog(), in order: each entry is
     * ['event' => string, 'data' => mixed, 'timestamp' => float]. Useful for
     * building your own view of a run (tool calls with their arguments and
     * results, usage per response). Empty unless enableActivityLogging() is on.
     *
     * @return list<array{event: string, data: mixed, timestamp: float}>
     */
    public function getActivityEvents(): array
    {
        if ($this->onEvent instanceof \NanoAgent\Events\ActivityLogger) {
            return array_values($this->onEvent->getLogs());
        }
        return [];
    }

    /**
     * Emit an event through the registered event handler, if any.
     *
     * @param string $event The name/type of the event.
     * @param mixed $data Contextual information for the event.
     */
    private function log(string $event, mixed $data = null): void
    {
        if ($this->onEvent) {
            call_user_func($this->onEvent, $event, $data);
        }
    }

    /**
     * Add a piece of context that will be injected into the system instructions.
     *
     * @param string $label A descriptive name for the context (e.g., 'UserInfo').
     * @param string $content The actual data or text.
     */
    public function addContext(string $label, string $content): void
    {
        $this->context[$label] = $content;
    }

    /**
     * Access the current context map.
     *
     * Chiefly useful for snapshotting/restoring context around a scoped
     * operation (see Task::execute()), so callers don't have to track which
     * keys they added.
     *
     * @return array<string, string>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * Overwrite/restore the context map wholesale.
     *
     * @param array<string, string> $context
     */
    public function setContext(array $context): void
    {
        $this->context = $context;
    }

    /**
     * Add a new tool capability to the agent.
     *
     * @param \NanoAgent\Contracts\Tool $tool
     */
    public function registerTool(\NanoAgent\Contracts\Tool $tool): void
    {
        $this->tools[$tool->getName()] = $tool;
    }

    /**
     * Attach a guardrail to this Agent.
     *
     * The guardrail is checked at the tool execution boundary: stop-listed
     * tools are refused before execution, and (when enabled) decoded
     * arguments are validated against the tool's JSON Schema before `execute`
     * is invoked. Calling with `Guardrail::none()` or never calling this
     * method leaves the current behavior unchanged.
     *
     * @param Guardrail $guard
     * @return $this
     */
    public function guard(Guardrail $guard): self
    {
        $this->guard = $guard;
        return $this;
    }

    /**
     * Discover every tool exposed by an MCP (Model Context Protocol) server
     * and register each one as a Tool, so the agent can call them exactly
     * like local FunctionTool instances.
     *
     * Each registered MCP tool adds its full JSON Schema to every LLM request
     * for as long as it stays registered, so registering a 50-tool server
     * costs 50 tool definitions on every turn. To keep that cost under control:
     *
     * - $allowlist: when non-null, only the named tools are registered
     *   (a tool the server does not expose is a no-op, not an error).
     * - Re-calling this method for the same client reconciles the server's
     *   tools instead of duplicating them: tools still in the allowlist stay,
     *   tools no longer allowed are removed from the agent.
     *
     * @param \NanoAgent\Mcp\McpClient $client
     * @param string[]|null $allowlist Tool names to register; null (default)
     *                                 registers everything the server exposes.
     * @return string[] Names of the tools that are registered after this call.
     */
    public function registerMcpServer(\NanoAgent\Mcp\McpClient $client, ?array $allowlist = null): array
    {
        $names = [];
        foreach ($client->listTools() as $tool) {
            $name = $tool['name'];
            $allowed = $allowlist === null || in_array($name, $allowlist, true);
            if ($allowed) {
                $this->mcpTools[$name] = [
                    'client' => $client,
                    'tool' => [
                        'name' => $name,
                        'description' => $tool['description'] ?? '',
                        'inputSchema' => $tool['inputSchema'] ?? [],
                    ],
                ];
                $names[] = $name;
            } else {
                unset($this->mcpTools[$name]);
            }
        }
        $this->reconcileMcpTools();
        return $names;
    }

    /**
     * Make the registered McpTool set match the raw tools discovered from MCP
     * servers: wraps tools that aren't wrapped yet and removes wrappers whose
     * raw entry was dropped (e.g. no longer in the allowlist). Non-MCP tools
     * in $this->tools are untouched.
     */
    private function reconcileMcpTools(): void
    {
        $desired = array_fill_keys(array_keys($this->mcpTools), true);
        foreach ($this->tools as $name => $tool) {
            if (!$tool instanceof \NanoAgent\Tools\McpTool) {
                continue;
            }
            if (isset($desired[$name])) {
                $raw = $this->mcpTools[$name];
                if ($raw['tool'] !== $tool->getDefinition()) {
                    // Schema or client changed — swap in a fresh wrapper.
                    $this->registerTool(new \NanoAgent\Tools\McpTool(
                        $raw['client'],
                        $raw['tool']['name'],
                        $raw['tool']['description'],
                        $raw['tool']['inputSchema']
                    ));
                }
                unset($desired[$name]);
            } else {
                unset($this->tools[$name]);
            }
        }
        foreach ($this->mcpTools as $name => $raw) {
            if (isset($desired[$name])) {
                $this->registerTool(new \NanoAgent\Tools\McpTool(
                    $raw['client'],
                    $raw['tool']['name'],
                    $raw['tool']['description'],
                    $raw['tool']['inputSchema']
                ));
            }
        }
    }

    /**
     * Execute a chat round with the agent. 
     * Handles the interaction loop, including automatic tool execution and follow-up requests.
     *
     * @param string $message The user's input.
     * @return string The agent's final text response.
     */
    public function chat(string $message): string
    {
        // Add user input to history.
        $this->history[] = ['role' => 'user', 'content' => $message];
        $this->log('message.user', $message);

        // Build the system instructions by injecting all registered context.
        $fullSystemPrompt = ContextBuilder::build($this->systemPrompt, $this->context);

        $iterations = 0;
        $this->providerCalls = 0;
        $this->toolCallsExecuted = 0;

        while (true) {
            $iterations++;
            $this->providerCalls++;
            $this->enforceLoopLimits($iterations, $this->providerCalls);
            if ($iterations > $this->maxIterations) {
                throw new \NanoAgent\Exceptions\AgentException(
                    "Exceeded maximum tool-call iterations ({$this->maxIterations}) in a single chat() call. "
                    . "This usually means the model is stuck in a tool-calling loop."
                );
            }

            $messages = [['role' => 'system', 'content' => $fullSystemPrompt]];
            $messages = array_merge($messages, $this->history);

            $toolDefinitions = array_values(array_map(fn($t) => $t->toArray(), $this->tools));

            $this->log('request.start', [
                'model' => get_class($this->provider),
                'tools_count' => count($toolDefinitions)
            ]);
            
            $response = $this->executeWithMiddleware(
                fn(array $msgs, array $tools) => $this->provider->send($msgs, $tools),
                'send',
                [$messages, $toolDefinitions]
            );
            $this->log('request.end', $response);
            $this->recordUsage($response);

            // Record assistant's message in the thread.
            $assistantMessage = ['role' => 'assistant', 'content' => $response['content'] ?? ''];
            if (!empty($response['tool_calls'])) {
                $assistantMessage['tool_calls'] = $response['tool_calls'];
            }
            $this->history[] = $assistantMessage;

            // If no tools were called, we have the final answer.
            if (empty($response['tool_calls'])) {
                $this->persistHistory();
                return $response['content'] ?? '';
            }

            // Process requested tool calls, feeding results back into history for the next round.
            $this->runToolCalls($response['tool_calls']);
        }
    }

    /**
     * Execute a batch of tool calls returned by the provider and append each
     * result to the conversation history as a 'tool' message. Shared by both
     * chat() and stream() so their tool-calling loops behave identically.
     *
     * @param array $toolCalls Tool calls in the standardized provider response format.
     */
    private function runToolCalls(array $toolCalls): void
    {
        $this->toolCallsExecuted += count($toolCalls);
        $this->enforceLoopLimits($this->providerCalls, $this->providerCalls, count($toolCalls));

        $this->executeWithMiddleware(
            fn(array $calls) => $this->executeToolCallsInternal($calls),
            'runToolCalls',
            [$toolCalls]
        );
    }

    /**
     * Internal tool call execution without middleware wrapping.
     * Used by the middleware pipeline.
     *
     * @param array $toolCalls
     */
    private function executeToolCallsInternal(array $toolCalls): void
    {
        foreach ($toolCalls as $toolCall) {
            $functionName = $toolCall['function']['name'];
            $rawArgs = $toolCall['function']['arguments'] ?? '';
            $functionArgs = json_decode($rawArgs, true);
            $argsAreValid = json_last_error() === JSON_ERROR_NONE && is_array($functionArgs);
            $callId = $toolCall['id'];

            $this->log('tool.execute', ['name' => $functionName, 'args' => $argsAreValid ? $functionArgs : $rawArgs]);

            // G1 policy evaluation is enforced by PolicyInterceptor at the
            // runToolCalls middleware/beforeTool boundary when governance is configured.
            $blocked = false;
            $output = '';

            if ($this->guard !== null && in_array($functionName, $this->guard->stopList(), true)) {
                $result = \NanoAgent\Guardrail\GuardResult::denied(
                    $functionName,
                    "Tool '$functionName' is blocked by the stop list."
                );
                $output = json_encode($result->toResultArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $blocked = true;
            }

            if (!$blocked && !$argsAreValid) {
                // Feed the parse failure back to the model rather than passing malformed
                // input to the tool, so it has a chance to retry with valid JSON.
                $output = "Error: tool '$functionName' received invalid arguments JSON ("
                    . json_last_error_msg() . "): " . $rawArgs;
                $blocked = true;
            }

            if (!$blocked && isset($this->tools[$functionName]) && $this->guard !== null && $this->guard->validatesArguments()) {
                $schema = $this->toolSchema($this->tools[$functionName]);
                $violation = (new JsonSchemaValidator())->validate($functionName, $functionArgs, $schema);
                if ($violation !== null && !$violation->isOk()) {
                    $output = json_encode($violation->toResultArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $blocked = true;
                }
            }

            if (!$blocked) {
                if (isset($this->tools[$functionName])) {
                    try {
                        $result = $this->tools[$functionName]->execute($functionArgs);
                        // JSON_UNESCAPED_UNICODE/JSON_UNESCAPED_SLASHES keep non-ASCII tool
                        // output compact instead of inflating it into \uXXXX escapes, which
                        // wastes tokens once this is fed back to the model. JSON_THROW_ON_ERROR
                        // turns an unencodable result into a caught error below instead of
                        // silently feeding the model an empty string.
                        $output = is_string($result)
                            ? $result
                            : json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    } catch (\Throwable $e) {
                        $output = "Error executing tool: " . $e->getMessage();
                    }
                } else {
                    $output = "Tool not found: $functionName";
                }
            }

            // Feed the tool result back into the conversation history.
            $this->history[] = [
                'role' => 'tool',
                'tool_call_id' => $callId,
                'name' => $functionName,
                'content' => $output
            ];

            $this->log('tool.result', ['name' => $functionName, 'output' => $output]);
        }
    }

    /**
     * Extract the JSON Schema (parameters) for a tool from its definition.
     *
     * FunctionTool exposes it under toArray()['function']['parameters'];
     * McpTool uses inputSchema.
     *
     * @param \NanoAgent\Contracts\Tool $tool
     * @return array
     */
    private function toolSchema(\NanoAgent\Contracts\Tool $tool): array
    {
        $definition = $tool->toArray();
        $schema = $definition['function']['parameters'] ?? [];
        if (!is_array($schema)) {
            $schema = [];
        }
        return $schema;
    }


    /**
     * Attach a Memory driver so the conversation survives across stateless requests.
     *
     * The stored history for $sessionId is loaded immediately and replaces the
     * current in-process history. From then on the history is saved after every
     * completed chat()/stream() call and on setHistory()/clearHistory(). A call
     * that throws mid-turn is not saved, so storage always holds the last
     * completed turn.
     *
     * For G9 isolation, if a tenant has been configured via setRunContext() and
     * the provided memory is not already TenantScopedMemory, the memory is wrapped
     * in a TenantScopedMemory for that tenant. This prevents cross-tenant reads/writes
     * through a shared backing store.
     *
     * @param Memory $memory Storage driver (FileMemory, PdoMemory, ArrayMemory, or your own).
     * @param string $sessionId Identifies the conversation (user id, chat id, ...).
     */
    public function setMemory(Memory $memory, string $sessionId): void
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            throw new \InvalidArgumentException('sessionId must not be empty.');
        }

        // Keep the raw store so setRunContext() can (re-)scope it to a tenant later.
        $this->unscopedMemory = $memory instanceof \NanoAgent\Memory\TenantScopedMemory ? null : $memory;
        if ($this->tenantId !== null && $this->unscopedMemory !== null) {
            $memory = new \NanoAgent\Memory\TenantScopedMemory($this->unscopedMemory, $this->tenantId);
        }

        $this->memory = $memory;
        $this->sessionId = $sessionId;
        if ($this->runId === null) {
            $this->runId = $sessionId;
        }
        if ($this->traceId === null) {
            $this->traceId = $this->runId;
        }

        $this->history = $this->memory->load($sessionId);
        $this->log('memory.load', ['session_id' => $sessionId, 'messages' => count($this->history)]);
    }

    /**
     * Retrieve the attached Memory driver, if any.
     *
     * @return Memory|null
     */
    public function getMemory(): ?Memory
    {
        return $this->memory;
    }

    /**
     * Retrieve the session id used with the attached Memory driver, if any.
     *
     * @return string|null
     */
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }

    /**
     * Write the current history to the attached Memory driver, if any.
     */
    private function persistHistory(): void
    {
        if ($this->memory === null || $this->sessionId === null) {
            return;
        }

        $this->memory->save($this->sessionId, $this->history);
        $this->log('memory.save', ['session_id' => $this->sessionId, 'messages' => count($this->history)]);
    }

    /**
     * Clear all messages from the conversation history, including the stored
     * copy when a Memory driver is attached.
     */
    public function clearHistory(): void
    {
        $this->history = [];

        if ($this->memory !== null && $this->sessionId !== null) {
            $this->memory->clear($this->sessionId);
            $this->log('memory.clear', ['session_id' => $this->sessionId]);
        }
    }

    /**
     * Access the current conversation history.
     *
     * @return array
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    /**
     * Overwrite/Restore the conversation history. Persisted immediately when a
     * Memory driver is attached.
     *
     * @param array $history
     */
    public function setHistory(array $history): void
    {
        $this->history = $history;
        $this->persistHistory();
    }

    /**
     * Stream a chat response from the AI provider.
     *
     * Mirrors chat()'s tool-calling loop: if the provider's streamed response
     * includes tool calls, they are executed and a follow-up request is streamed,
     * up to maxIterations. $onToken only receives text content chunks — tool-call
     * argument deltas are accumulated by the provider and never forwarded to it.
     *
     * @param string $message User input.
     * @param callable $onToken Callback invoked for each received text token.
     * @return string The final aggregated text response.
     */
    public function stream(string $message, callable $onToken): string
    {
        $this->history[] = ['role' => 'user', 'content' => $message];
        $this->log('message.user', $message);

        $fullSystemPrompt = ContextBuilder::build($this->systemPrompt, $this->context);

        $iterations = 0;
        $this->providerCalls = 0;
        $this->toolCallsExecuted = 0;

        while (true) {
            $iterations++;
            $this->providerCalls++;
            $this->enforceLoopLimits($iterations, $this->providerCalls);
            if ($iterations > $this->maxIterations) {
                throw new \NanoAgent\Exceptions\AgentException(
                    "Exceeded maximum tool-call iterations ({$this->maxIterations}) in a single stream() call. "
                    . "This usually means the model is stuck in a tool-calling loop."
                );
            }

            $messages = [['role' => 'system', 'content' => $fullSystemPrompt]];
            $messages = array_merge($messages, $this->history);

            $toolDefinitions = array_values(array_map(fn($t) => $t->toArray(), $this->tools));

            $this->log('request.start_stream', ['model' => get_class($this->provider)]);

            $response = $this->executeWithMiddleware(
                fn(array $msgs, callable $onToken, array $tools) => $this->provider->stream($msgs, $onToken, $tools),
                'stream',
                [$messages, $onToken, $toolDefinitions]
            );

            $this->log('request.end_stream', $response);
            $this->recordUsage($response);

            $assistantMessage = ['role' => 'assistant', 'content' => $response['content'] ?? ''];
            if (!empty($response['tool_calls'])) {
                $assistantMessage['tool_calls'] = $response['tool_calls'];
            }
            $this->history[] = $assistantMessage;

            if (empty($response['tool_calls'])) {
                $this->persistHistory();
                return $response['content'] ?? '';
            }

            $this->runToolCalls($response['tool_calls']);
        }
    }

    /**
     * Stream a chat response as typed events, for SSE or any other framing.
     *
     * Opt-in alternative to stream(): instead of pushing text deltas into a
     * callback, yields StreamEvent objects (token, tool, done) that an HTTP
     * handler can forward one per Server-Sent Event and a JS consumer can
     * dispatch on. Shares stream()'s tool loop, middleware and history
     * persistence; only the output shape differs.
     *
     * Tokens are collected per provider round and yielded once the provider
     * call returns, because providers emit them from inside HttpClient's write
     * callback and a generator cannot yield from there. Within one round the
     * token order is the provider's; a round's tokens all precede its tool
     * events.
     *
     * @param string $message User input.
     * @return \Generator<int, StreamEvent, mixed, string> Yields token, tool
     *     and done events in order; returns the final aggregated text (the
     *     same value stream() returns) once the done event has been yielded.
     * @throws \NanoAgent\Exceptions\AgentException When the tool-call loop exceeds maxIterations.
     * @throws \NanoAgent\Exceptions\ProviderException When the provider request fails.
     */
    public function streamSSE(string $message): \Generator
    {
        $this->history[] = ['role' => 'user', 'content' => $message];
        $this->log('message.user', $message);

        $fullSystemPrompt = ContextBuilder::build($this->systemPrompt, $this->context);

        $iterations = 0;
        $toolCalls = 0;
        $this->providerCalls = 0;
        $this->toolCallsExecuted = 0;

        while (true) {
            $iterations++;
            $this->providerCalls++;
            $this->enforceLoopLimits($iterations, $this->providerCalls);

            $messages = [['role' => 'system', 'content' => $fullSystemPrompt]];
            $messages = array_merge($messages, $this->history);

            $toolDefinitions = array_values(array_map(fn($t) => $t->toArray(), $this->tools));

            $this->log('request.start_stream', ['model' => get_class($this->provider)]);

            if ($iterations > $this->maxIterations) {
                throw new \NanoAgent\Exceptions\AgentException(
                    "Exceeded maximum tool-call iterations ({$this->maxIterations}) in a single streamSSE() call. "
                    . "This usually means the model is stuck in a tool-calling loop."
                );
            }

            // The provider calls $onToken from inside HttpClient's write callback,
            // where a generator cannot yield, so buffer the round's tokens and
            // yield them once the provider returns.
            $tokens = [];
            $onToken = function ($token) use (&$tokens): void {
                if (is_string($token) && $token !== '') {
                    $tokens[] = $token;
                }
            };

            $response = $this->executeWithMiddleware(
                fn(array $msgs, callable $onToken, array $tools) => $this->provider->stream($msgs, $onToken, $tools),
                'stream',
                [$messages, $onToken, $toolDefinitions]
            );

            $this->log('request.end_stream', $response);
            $this->recordUsage($response);

            foreach ($tokens as $token) {
                yield StreamEvent::token($token);
            }

            // Normalize once so the event ids, the assistant message and the
            // tool_call_id the shared loop writes to history all agree. The shared
            // loop reads ['id'] without a fallback, so a provider call without an
            // id gets its call_<index> fallback here, before it reaches that loop.
            $calls = [];
            $normalizedToolCalls = [];
            foreach (array_values($response['tool_calls'] ?? []) as $index => $toolCall) {
                $call = [
                    'id'        => self::toolCallString($toolCall['id'] ?? null) ?? "call_{$index}",
                    'type'      => 'function',
                    'function'  => [
                        'name'      => self::toolCallString($toolCall['function']['name'] ?? null) ?? '',
                        'arguments' => self::toolCallString($toolCall['function']['arguments'] ?? null) ?? '',
                    ],
                ];
                $calls[] = ['id' => $call['id'], 'name' => $call['function']['name'], 'arguments' => $call['function']['arguments'], 'index' => $index];
                $normalizedToolCalls[] = $call;
            }

            // The assistant message records the calls as the provider made them,
            // exactly as stream() and chat() would record them.
            $assistantMessage = ['role' => 'assistant', 'content' => $response['content'] ?? ''];
            if (!empty($response['tool_calls'])) {
                $assistantMessage['tool_calls'] = $response['tool_calls'];
            }
            $this->history[] = $assistantMessage;

            if (empty($response['tool_calls'])) {
                $this->persistHistory();
                yield StreamEvent::done($response['content'] ?? '', $toolCalls);
                return $response['content'] ?? '';
            }

            foreach ($calls as $call) {
                yield StreamEvent::tool(StreamEvent::PHASE_START, $call['id'], $call['name'], $call['index'], $call['arguments'], null);
            }

            // runToolCalls() appends one role:tool message per call, in call order,
            // and is the only record of the output that survives middleware
            // (Interceptor::onRunToolCalls() returns void), so read results from history.
            // Match results by tool_call_id, not position: a custom interceptor may
            // append results out of call order (the built-in ones keep it).
            $historyBefore = count($this->history);
            $this->runToolCalls($normalizedToolCalls);
            /** @var array<string, array<string, mixed>> $resultsById */
            $resultsById = [];
            /** @var array<int, array<string, mixed>> $newMessages */
            $newMessages = array_slice($this->history, $historyBefore);
            foreach ($newMessages as $message) {
                $id = $message['tool_call_id'] ?? null;
                if (is_string($id) && !isset($resultsById[$id])) {
                    $resultsById[$id] = $message;
                }
            }

            foreach ($calls as $call) {
                yield StreamEvent::tool(
                    StreamEvent::PHASE_END,
                    $call['id'],
                    $call['name'],
                    $call['index'],
                    $call['arguments'],
                    (string) ($resultsById[$call['id']]['content'] ?? '')
                );
                $toolCalls++;
            }
        }
    }

    /**
     * Throw when the optional harness LoopLimits are exceeded.
     *
     * @param int $iterations Loop iterations so far in this call.
     * @param int $providerCalls Provider calls so far in this call.
     * @param int $pendingToolCalls Tool calls just requested and counted, but not run yet.
     * @throws \NanoAgent\Exceptions\AgentException
     */
    private function enforceLoopLimits(int $iterations, int $providerCalls, int $pendingToolCalls = 0): void
    {
        if ($this->loopLimits === null
            || !$this->loopLimits->isExpired($iterations, $providerCalls, $this->toolCallsExecuted)) {
            return;
        }

        throw new \NanoAgent\Exceptions\AgentException(sprintf(
            'Loop limits exceeded. Iterations %d/%d, provider calls %d/%d, tool calls %d/%d%s%s.',
            $iterations,
            $this->loopLimits->maxIterations,
            $providerCalls,
            $this->loopLimits->maxProviderCalls,
            $this->toolCallsExecuted,
            $this->loopLimits->maxToolCalls,
            $pendingToolCalls > 0
                ? sprintf(
                    ' (including the %d just requested, which %s not run)',
                    $pendingToolCalls,
                    $pendingToolCalls === 1 ? 'was' : 'were'
                )
                : '',
            $this->loopLimits->deadline !== null ? ', deadline ' . date('c', (int) $this->loopLimits->deadline) : ''
        ));
    }

    /**
     * Coerce a provider-supplied tool-call field to string, or null when absent.
     *
     * Providers are expected to send strings here; this keeps a malformed
     * response from becoming a TypeError inside streamSSE().
     *
     * @param mixed $value
     * @return string|null
     */
    private static function toolCallString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return is_string($value) ? $value : (string) $value;
    }


    /**
     * Execute an operation through the middleware pipeline.
     * 
     * If no middleware is registered, executes the operation directly (opt-in behavior).
     * Otherwise, chains interceptors in registration order (first = outermost).
     *
     * Each interceptor receives the pipeline arguments followed by $next.
     * Calling $next() runs the rest of the pipeline with the arguments the
     * interceptor received; calling $next(...$replacements) runs it with the
     * replacements, in the order the interceptor method documents (onSend:
     * messages, tools; onStream: messages, onToken, tools; onRunToolCalls:
     * toolCalls). That is how an interceptor such as PiiScrubInterceptor
     * rewrites the messages or tool calls before they reach the provider.
     *
     * @param callable $operation The core operation; called with the args the innermost interceptor hands to $next.
     * @param string $method The interceptor method name ('send', 'stream', 'runToolCalls')
     * @param array $args Arguments to pass to the outermost interceptor
     * @return mixed The result of the operation
     */
    private function executeWithMiddleware(
        callable $operation,
        string $method,
        array $args
    ): mixed {
        if (empty($this->middlewares)) {
            return $operation(...$args);
        }

        // Build the chain from innermost to outermost (reverse order). Each link
        // remembers the arguments it was invoked with, so an interceptor that
        // calls $next() with no arguments keeps them (e.g. RetryInterceptor),
        // while one that forwards modified arguments (e.g. PiiScrubInterceptor's
        // scrubbed messages) replaces them for everything downstream.
        $chain = $operation;
        foreach (array_reverse($this->middlewares) as $middleware) {
            $chain = $this->linkInterceptor($chain, $middleware, $method);
        }

        return $chain(...$args);
    }

    /**
     * Wrap $next in the interceptor's hook for $method, falling back to the
     * arguments this link was called with when the interceptor invokes $next()
     * without any.
     *
     * @param callable $next The next link, or the operation for the innermost interceptor.
     * @param Interceptor $middleware
     * @param string $method 'send', 'stream' or 'runToolCalls'
     * @return callable
     */
    private function linkInterceptor(callable $next, Interceptor $middleware, string $method): callable
    {
        return function(...$args) use ($next, $middleware, $method) {
            $forward = function(...$forwarded) use ($next, $args) {
                return $next(...($forwarded ?: $args));
            };
            $interceptorMethod = 'on' . ucfirst($method);
            return $middleware->$interceptorMethod(...[...$args, $forward]);
        };
    }
}
