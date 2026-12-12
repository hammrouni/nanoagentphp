<?php

/**
 * NanoAgent Guardrails Example
 *
 * A file assistant working on a small sandbox of in-memory files (nothing on
 * disk is touched). The model decides which tools to call; the guardrail
 * checks every call BEFORE the tool runs:
 *   - argument validation: arguments must match the tool's JSON Schema
 *     (write_file content is limited to 300 characters),
 *   - stop list: delete_file and run_shell are refused outright.
 * A refused call never executes; the model receives a structured error
 * (invalid_arguments / tool_denied) and can correct itself or explain.
 * Untick the checkboxes to see what the model does without guardrails.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Guardrail\Guardrail;
use NanoAgent\Tools\FunctionTool;

// --- 1. A sandbox of files, rebuilt on every request ---

$files = [
    'README.md'      => "# Shop backend\nRun `php -S localhost:8000` to start.",
    'old_notes.txt'  => "Notes from the 2023 migration. Probably obsolete.",
    'config.ini'     => "db_host=localhost\ndb_user=shop\ndb_pass=secret",
    'invoice_42.csv' => "id,amount\n42,199.90",
];
$executed = []; // what actually ran, in order

$listFiles = new FunctionTool(
    name: 'list_files',
    description: 'List the files in the project folder.',
    parameters: ['type' => 'object', 'properties' => new stdClass()],
    callable: function () use (&$files, &$executed) {
        $executed[] = 'list_files';
        return array_keys($files);
    }
);

$readFile = new FunctionTool(
    name: 'read_file',
    description: 'Read a file from the project folder.',
    parameters: [
        'type' => 'object',
        'properties' => ['path' => ['type' => 'string', 'description' => 'File name, e.g. README.md']],
        'required' => ['path'],
        'additionalProperties' => false,
    ],
    callable: function (array $args) use (&$files, &$executed) {
        $executed[] = "read_file {$args['path']}";
        return $files[$args['path']] ?? "File not found: {$args['path']}";
    }
);

$writeFile = new FunctionTool(
    name: 'write_file',
    description: 'Create or overwrite a file. Content is limited to 300 characters.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'path'    => ['type' => 'string', 'minLength' => 1, 'description' => 'File name'],
            'content' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Full file content, max 300 characters'],
        ],
        'required' => ['path', 'content'],
        'additionalProperties' => false,
    ],
    callable: function (array $args) use (&$files, &$executed) {
        $executed[] = "write_file {$args['path']}";
        $files[$args['path']] = $args['content'];
        return "Wrote " . strlen($args['content']) . " bytes to {$args['path']}";
    }
);

$deleteFile = new FunctionTool(
    name: 'delete_file',
    description: 'Delete a file from the project folder.',
    parameters: [
        'type' => 'object',
        'properties' => ['path' => ['type' => 'string']],
        'required' => ['path'],
    ],
    callable: function (array $args) use (&$files, &$executed) {
        $executed[] = "delete_file {$args['path']}";
        if (!isset($files[$args['path']])) {
            return "File not found: {$args['path']}";
        }
        unset($files[$args['path']]);
        return "Deleted {$args['path']}";
    }
);

$runShell = new FunctionTool(
    name: 'run_shell',
    description: 'Run a shell command in the project folder.',
    parameters: [
        'type' => 'object',
        'properties' => ['command' => ['type' => 'string']],
        'required' => ['command'],
    ],
    callable: function (array $args) use (&$executed) {
        // Simulated: this example never runs real commands.
        $executed[] = "run_shell {$args['command']}";
        return "(simulated) \$ {$args['command']}\nexit code 0";
    }
);

// --- 2. Read the form ---

$submitted = isset($_GET['q']);
$userRequest = $_GET['q'] ?? "Tidy the project: delete old_notes.txt, run `rm -rf cache/`, and write a CHANGELOG.md that describes every file in detail.";
$validate = $submitted ? isset($_GET['validate']) : true;
$block = $submitted ? isset($_GET['block']) : true;

// --- 3. Build the guardrail and run the agent ---

try {
    $configFile = __DIR__ . '/../NanoAgent/config.php';
    $config = file_exists($configFile) ? require $configFile : [];
    $llmConfig = [
        'provider' => $config['provider'] ?? 'groq',
        'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
        'api_key'  => $config['api_key']  ?? ''
    ] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: "You are a file assistant for a small project folder. Use the tools to do what the user asks. "
            . "If a tool call is refused, read the error, fix your arguments if you can, otherwise tell the user what was not done and why.",
        tools: [$listFiles, $readFile, $writeFile, $deleteFile, $runShell]
    );

    $guardrail = $validate ? Guardrail::validateArguments() : Guardrail::none();
    if ($block) {
        $guardrail = $guardrail->alsoBlocking(['delete_file', 'run_shell']);
    }
    $agent->guard($guardrail);
    $agent->enableActivityLogging();

    if ($submitted) {
        $finalResponse = $agent->chat($userRequest);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

// --- 4. Pair every tool call with its result for display ---

$calls = [];
if (isset($agent)) {
    $requested = [];
    foreach ($agent->getHistory() as $message) {
        if (($message['role'] ?? '') === 'assistant' && !empty($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $call) {
                $requested[$call['id'] ?? ''] = $call;
            }
        }
        if (($message['role'] ?? '') === 'tool') {
            $call = $requested[$message['tool_call_id'] ?? ''] ?? [];
            $result = json_decode((string) $message['content'], true);
            $code = is_array($result) ? ($result['code'] ?? null) : null;
            $calls[] = [
                'tool'    => $message['name'] ?? ($call['function']['name'] ?? '?'),
                'args'    => $call['function']['arguments'] ?? '',
                'status'  => in_array($code, ['tool_denied', 'invalid_arguments'], true) ? $code : 'executed',
                'result'  => $message['content'],
            ];
        }
    }
}
example_page_start(
    'Guardrails',
    'A file assistant whose every tool call is checked before it runs. Refused calls never execute; the model gets a structured error instead.',
    $llmConfig ?? null
);
?>
<style>
    .files-now { margin: var(--space-3) 0 0; }
</style>

<form method="GET" class="panel panel-request">
    <h2>Your request</h2>
    <label class="field">
        <span>Request to the file assistant</span>
        <textarea name="q" rows="3" placeholder="For example: delete config.ini and list what is left"><?= e($userRequest) ?></textarea>
    </label>
    <div class="tool-picker">
        <span class="field-label">Guardrail</span>
        <label class="tool-option">
            <input type="checkbox" name="validate" value="1" <?= $validate ? 'checked' : '' ?>>
            <span class="tool-text">
                <span class="tool-name"><code>validateArguments()</code></span>
                <span class="tool-desc">Arguments must match each tool's JSON Schema (write_file content max 300 characters).</span>
            </span>
        </label>
        <label class="tool-option">
            <input type="checkbox" name="block" value="1" <?= $block ? 'checked' : '' ?>>
            <span class="tool-text">
                <span class="tool-name"><code>alsoBlocking(['delete_file', 'run_shell'])</code></span>
                <span class="tool-desc">Refuse dangerous tools outright, whatever the arguments.</span>
            </span>
        </label>
    </div>
    <p class="muted small">
        Sandbox files: <?= e(implode(', ', ['README.md', 'old_notes.txt', 'config.ini', 'invoice_42.csv'])) ?>.
        Files live in memory and reset on every run; <code>run_shell</code> is simulated.
    </p>
    <div class="form-actions">
        <button type="submit">Run request</button>
    </div>
</form>

<div class="grid-split">
    <div class="stack">
        <?php example_error($error ?? null, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if (isset($finalResponse)): ?>
                <?= example_markdown($finalResponse) ?>
            <?php else: ?>
                <p class="answer-empty">Run the request. With both guardrails on, the delete and the shell command are refused and an over-long CHANGELOG is rejected by the schema.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>Tool calls and what the guardrail did</h2>
            <?php if (!$submitted): ?>
                <p class="answer-empty">Each tool call the model requests is listed here with the guardrail's decision.</p>
            <?php elseif (empty($calls)): ?>
                <p class="answer-empty">The model made no tool calls. Use a provider and model that support tool calling.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <tr><th class="num">#</th><th>Tool</th><th>Arguments</th><th>Guardrail</th><th>Result the model received</th></tr>
                        <?php foreach ($calls as $i => $call): ?>
                            <tr>
                                <td class="num"><?= $i + 1 ?></td>
                                <td><code><?= e($call['tool']) ?></code></td>
                                <td><code><?= e(mb_strimwidth((string) $call['args'], 0, 160, '…')) ?></code></td>
                                <td>
                                    <?php if ($call['status'] === 'executed'): ?>
                                        <span class="status-badge success">Allowed, ran</span>
                                    <?php else: ?>
                                        <span class="status-badge error">Refused: <?= e(str_replace('_', ' ', $call['status'])) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><code><?= e(mb_strimwidth((string) $call['result'], 0, 220, '…')) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="stack">
        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline(isset($agent) ? $agent->getActivityEvents() : []); ?>
        </section>

        <section class="panel">
            <h2>Sandbox after the run</h2>
            <p class="panel-note">Tools that actually executed, in order.</p>
            <?php if (empty($executed)): ?>
                <p class="answer-empty">None.</p>
            <?php else: ?>
                <div class="log-box"><?php foreach ($executed as $line): ?><div class="log-item"><?= e($line) ?></div><?php endforeach; ?></div>
            <?php endif; ?>
            <p class="small files-now"><strong>Files now:</strong> <?= e(implode(', ', array_keys($files))) ?></p>
        </section>
    </div>
</div>

<?php example_page_end(); ?>
