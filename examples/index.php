<?php

/**
 * Index of the runnable examples, grouped as a learning path.
 * Every page calls the model configured in NanoAgent/config.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/components/layout.php';

$groups = [
    [
        'title' => 'Start here',
        'intro' => 'One agent, one request. Tools, chat, streaming and typed output.',
        'items' => [
            ['basic.php', 'Basic task', 'An agent with one custom tool runs a goal with background context.', 'Task, FunctionTool'],
            ['chat.php', 'Chat', 'A conversation kept in the PHP session, one message at a time.', 'Agent::chat()'],
            ['streaming.php', 'Streaming chat', 'Tokens appear as the model writes them, over Server-Sent Events.', 'Agent::stream()'],
            ['structured_output.php', 'Structured output', 'Pull typed JSON out of free text through a tool schema.', 'tool schema extraction'],
        ],
    ],
    [
        'title' => 'Tools and data',
        'intro' => 'Let the model call your PHP code, public APIs and remote MCP servers.',
        'items' => [
            ['advanced_tools.php', 'Advanced tools', 'Tools with typed parameters that read and change application state.', 'FunctionTool'],
            ['multi_tool_workflow.php', 'Multi-tool workflow', 'One request that needs several tools, called in sequence.', 'tool loop'],
            ['api_integration.php', 'API integration', 'The agent fetches live data from public HTTP APIs.', 'FunctionTool + curl'],
            ['mcp_tools.php', 'MCP tools', 'Tools discovered from a remote MCP server and called by the model.', 'registerMcpServer()'],
            ['knowledge_base_search.php', 'Knowledge base search', 'Answer questions from a private set of documents.', 'search tool'],
            ['agent_chain.php', 'Agent chain', 'A researcher agent hands its notes to a writer agent.', 'Orchestrator'],
        ],
    ],
    [
        'title' => 'Memory and state',
        'intro' => 'Conversations that survive a reload, and stores shared safely between users.',
        'items' => [
            ['memory_chat.php', 'Memory chat', 'History saved to disk and loaded on the next request.', 'FileMemory'],
            ['multi_tenant.php', 'Multi-tenant and loop limits', 'Two tenants share one store without seeing each other; loop limits stop a runaway tool loop.', 'TenantScopedMemory'],
        ],
    ],
    [
        'title' => 'Production',
        'intro' => 'What sits around the model call when real users and real money are involved.',
        'items' => [
            ['middleware.php', 'Middleware', 'A support assistant behind PII scrubbing, cache, budget, fallback, retry, rate limit and logging.', 'Interceptor'],
            ['guardrails.php', 'Guardrails', 'Dangerous tools blocked and arguments checked before any tool runs.', 'Guard, JsonSchemaValidator'],
            ['governance.php', 'Governance', 'Role-based policy, approval of writes and a tamper-evident audit log.', 'PolicyEngine, AuditLog'],
            ['cost_accounting_demo.php', 'Cost accounting', 'Chat and watch the tokens and cost of each answer add up at your price.', 'RateTable, SessionUsage'],
            ['harness.php', 'Harness', 'Plugin-loaded tools, history trimmed to a token budget, loop limits and a trace of every run.', 'Harness, Trace'],
            ['sse_framing.php', 'SSE framing', 'Typed token, tool and done events for a JavaScript client.', 'Agent::streamSSE()'],
            ['multi_provider.php', 'Multi-provider', 'The same request sent to several providers, side by side.', 'Provider'],
        ],
    ],
];

example_page_start(
    'NanoAgent examples',
    'Runnable pages that call the model in NanoAgent/config.php. Each one shows the answer and every step the agent took to reach it.',
    null,
    ''
);
?>

<?php foreach ($groups as $group): ?>
    <section class="example-group">
        <header>
            <h2><?= e($group['title']) ?></h2>
            <p><?= e($group['intro']) ?></p>
        </header>
        <ul class="example-list">
            <?php foreach ($group['items'] as [$href, $name, $desc, $api]): ?>
                <li>
                    <a href="<?= e($href) ?>">
                        <span class="example-name"><?= e($name) ?></span>
                        <span class="example-desc"><?= e($desc) ?></span>
                        <span class="example-api"><?= e($api) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>

<p class="muted small">Set the provider, model and API key in <code>NanoAgent/config.php</code> (copy <code>config.php.example</code>). For an OpenAI-compatible gateway, use provider <code>openai</code> with a <code>base_url</code>.</p>

<?php example_page_end(); ?>
