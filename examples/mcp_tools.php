<?php

/**
 * NanoAgent MCP (Model Context Protocol) Example
 *
 * Demonstrates connecting the Agent to an external MCP server and letting it
 * call the tools that server exposes, exactly as it would call a local
 * FunctionTool. Uses DeepWiki's public MCP server (https://mcp.deepwiki.com/mcp)
 * as a free, no-auth endpoint to test against — it exposes tools for asking
 * questions about the source and docs of any public GitHub repository.
 *
 * Two MCP features are demonstrated live:
 *   1. Discovery — McpClient::listTools() reports what the server offers and
 *      registers nothing, so the tool names are known *before* choosing.
 *   2. Allowlist — registerMcpServer() takes the names you pick. Every
 *      registered tool ships its JSON Schema on every request, so unchecked
 *      tools cost nothing. Re-calling it reconciles rather than duplicating:
 *      tools dropped from the list are removed from the agent.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Mcp\McpClient;

$mcpUrl = 'https://mcp.deepwiki.com/mcp';

// DeepWiki indexes public GitHub repos on demand, so an obscure/unvisited repo
// (e.g. this library's own) may not be indexed yet — default to one that's
// guaranteed to already be indexed, but let the user point it at any repo.
$repo = $_POST['repo'] ?? 'facebook/react';
$question = $_POST['question'] ?? 'What does this repository do, in two sentences?';

$isSubmit = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// LLM config: loaded first so the page header can show it even if the MCP server is down.
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

$availableTools = [];      // name => description, straight from the server
$discoveredTools = [];     // names actually registered on the agent
$finalResponse = '';
$error = null;
$agent = null;
$selected = [];
$skippedTools = [];

try {
    // --- 1. Connect to the MCP server and ask what it offers ---
    // listTools() performs the handshake and returns the raw tool list.
    // Nothing is registered on the agent yet.
    $mcpClient = new McpClient($mcpUrl);

    foreach ($mcpClient->listTools() as $tool) {
        $availableTools[$tool['name']] = $tool['description'] ?? '';
    }

    // On first load every tool is checked; afterwards the user's choice wins.
    // An absent 'tools' key on submit means every box was unticked — which is a
    // deliberate "register nothing", not a reason to fall back to all of them.
    if (!$isSubmit) {
        $selected = array_keys($availableTools);
    } else {
        $selected = isset($_POST['tools']) && is_array($_POST['tools'])
            ? array_values(array_filter($_POST['tools'], 'is_string'))
            : [];
    }

    // Drop anything the server does not expose. registerMcpServer() ignores
    // unknown names too, but filtering here keeps the UI honest.
    $selected = array_values(array_intersect($selected, array_keys($availableTools)));

    // --- 2. Build the agent and register only the selected tools ---

    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: "You are a research assistant with access to MCP tools for exploring GitHub repositories. "
            . "The user will name a repository as 'owner/repo'. Use the available tools to answer their question about it."
    );

    if ($selected !== []) {
        // Each returned tool behaves exactly like a local FunctionTool, and the
        // return value tells you which ones were actually registered.
        $discoveredTools = $agent->registerMcpServer($mcpClient, $selected);
    }
    $skippedTools = array_values(array_diff(array_keys($availableTools), $discoveredTools));

    $agent->enableActivityLogging();

    // --- 3. Ask the agent a question that requires calling the MCP server ---
    if ($isSubmit) {
        if ($discoveredTools === []) {
            $error = 'Select at least one MCP tool before asking a question. '
                . 'With none registered the agent has nothing to call.';
        } else {
            $finalResponse = $agent->chat("Repository: {$repo}\nQuestion: {$question}");
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

require_once __DIR__ . '/components/layout.php';

example_page_start(
    'MCP tools',
    'A research assistant that calls tools discovered from a remote MCP server (DeepWiki) instead of local PHP callables. You choose which tools it may use.',
    $agent ?? $llmConfig
);
?>

<form method="post" class="panel panel-request">
    <h2>Your request</h2>
    <p class="panel-note">
        Discovery: <code>McpClient::listTools()</code> asked <code><?= e($mcpUrl) ?></code> for its tools and registered nothing.
        Tick the ones to allow; <code>registerMcpServer($client, [...])</code> registers only those, and each registered tool's schema is sent with every request.
    </p>

    <?php if ($availableTools === []): ?>
        <p class="answer-empty">No tools discovered. The MCP handshake runs on page load; see the error below.</p>
    <?php else: ?>
        <p>
            <span class="status-badge skipped"><?= count($availableTools) ?> available</span>
            <?php if ($isSubmit): ?>
                <span class="status-badge success"><?= count($discoveredTools) ?> registered</span>
                <?php if ($skippedTools !== []): ?>
                    <span class="status-badge warning"><?= count($skippedTools) ?> not registered</span>
                <?php endif; ?>
            <?php endif; ?>
        </p>
        <div class="tool-picker">
            <?php foreach ($availableTools as $toolName => $toolDescription): ?>
                <?php $isChecked = in_array($toolName, $selected, true); ?>
                <label class="tool-option">
                    <input type="checkbox" name="tools[]" value="<?= e($toolName) ?>" <?= $isChecked ? 'checked' : '' ?>>
                    <div>
                        <div class="tool-name"><code><?= e($toolName) ?></code></div>
                        <?php if ($toolDescription !== ''): ?>
                            <div class="tool-desc"><?= e($toolDescription) ?></div>
                        <?php endif; ?>
                    </div>
                </label>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="fields">
        <label class="field">
            <span>Repository</span>
            <input type="text" name="repo" value="<?= e($repo) ?>" placeholder="owner/repo">
            <small>Any public GitHub repository DeepWiki has indexed.</small>
        </label>
        <label class="field">
            <span>Question</span>
            <input type="text" name="question" value="<?= e($question) ?>" placeholder="Your question">
        </label>
    </div>
    <div class="form-actions">
        <button type="submit">Ask</button>
    </div>
</form>

<?php example_error($error); ?>

<div class="grid-split">
    <section class="panel">
        <h2>Answer</h2>
        <?php if ($finalResponse !== ''): ?>
            <?= example_markdown($finalResponse) ?>
        <?php else: ?>
            <p class="answer-empty">Ask a question. The model calls the ticked DeepWiki tools over MCP and answers from what they return.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline($agent ? $agent->getActivityEvents() : []); ?>
    </section>
</div>

<?php if ($isSubmit): ?>
    <section class="panel">
        <h2>The code that ran</h2>
<pre class="code-box">// 1. Discover: registers nothing
$available = $mcpClient->listTools();

// 2. Register only the ticked tools
<?php if ($selected !== []): ?>
$discovered = $agent->registerMcpServer($mcpClient, [<?= e(implode(', ', array_map(fn(string $name) => "'" . $name . "'", $selected))) ?>]);
<?php else: ?>
// (nothing ticked: registerMcpServer() is skipped and the agent gets no tools)
$discovered = [];
<?php endif; ?>

// 3. Chat: the agent may call only the tools above</pre>
        <?php if ($skippedTools !== []): ?>
            <p class="panel-note small">
                Not registered this run, so their schemas stayed out of the request:
                <?php foreach ($skippedTools as $skipped): ?>
                    <code><?= e($skipped) ?></code>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php example_page_end(); ?>
