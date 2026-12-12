<?php

/**
 * NanoAgent Harness Example
 *
 * A plant-floor assistant built with the harness building blocks around the
 * agent loop:
 *   - PluginKernel loads the tools from examples/harness_plugins/ (a weather tool).
 *   - DefaultContextAssembler validates each request into a RunContext and trims
 *     the stored conversation to a token budget (pinned messages are always kept).
 *   - The Agent runs scoped to that run, under LoopLimits.
 *   - A Trace records every agent event with the run's identity.
 *
 * The full conversation is stored per tenant and session (FileMemory, wrapped in
 * TenantScopedMemory). Lower the history budget or keep chatting to see older
 * messages trimmed while pinned notes stay. Guide: docs/harness.md
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Harness\Context\DefaultContextAssembler;
use NanoAgent\Harness\Context\LoopLimits;
use NanoAgent\Harness\Plugin\PluginKernel;
use NanoAgent\Harness\Trace\Trace;
use NanoAgent\Memory\FileMemory;
use NanoAgent\Memory\TenantScopedMemory;

// --- Request input (kept in the form between requests) ---
$tenant   = trim($_POST['tenant'] ?? 'acme') ?: 'acme';
$userId   = trim($_POST['user'] ?? 'user-7') ?: 'user-7';
$role     = in_array($_POST['role'] ?? '', ['operator', 'supervisor'], true) ? $_POST['role'] : 'operator';
$budget   = max(50, min(4000, (int) ($_POST['budget'] ?? 300)));
$question = trim($_POST['q'] ?? '');
$pin      = isset($_POST['pin']);
$action   = $_POST['action'] ?? '';
$sessionId = 'plant-chat';

// Full conversation, stored per tenant: the Agent only ever sees the trimmed part.
$store = new TenantScopedMemory(new FileMemory(__DIR__ . '/memory/harness'), $tenant);

$error = null;
$answer = null;
$run = null;
$trace = null;
$loaded = [];
$tools = [];
$stored = [];
$storedBefore = 0;

$events = [];

// LLM config: provider, model, API key (and base_url for OpenAI-compatible gateways).
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

try {
    if ($action === 'reset') {
        $store->clear($sessionId);
    }
    $stored = $store->load($sessionId);

    // 1. Tools from plugin folders (each folder has a plugin.json manifest).
    $kernel = new PluginKernel();
    $loaded = $kernel->loadFromDirectory(__DIR__ . '/harness_plugins');
    foreach ($kernel->getPlugins() as $plugin) {
        foreach ($plugin->services() as $name => $service) {
            if (str_starts_with($name, 'tool.') && $service instanceof Tool) {
                $tools[] = $service;
            }
        }
    }

    if ($action === 'ask' && $question !== '') {
        $storedBefore = count($stored);
        // 2. Validate the request and fit the stored history into the budget.
        $run = (new DefaultContextAssembler())->assemble([
            'tenantId'  => $tenant,
            'sessionId' => $sessionId,
            'userId'    => $userId,
            'roles'     => [$role],
            'budget'    => ['maxTokens' => $budget],
            'prompt'    => "You are a plant-floor assistant for {$tenant}. Answer briefly. "
                . 'Use get_weather when the question depends on the weather.',
            'messages'  => $stored,
        ]);
        // 'pinned' is our own marker; providers only get the standard message fields.
        $kept = array_map(static function (array $m): array {
            unset($m['pinned']);
            return $m;
        }, $run->contextData['messages']);

        // 3. Run the agent scoped to this run.
        $agent = new Agent(llm: $llmConfig, systemPrompt: $run->contextData['prompt'], tools: $tools);
        $agent->setRunContext($run->tenantId, $run->sessionId, $run->runId, $run->traceId, $run->roles, $run->groups, $run->userId);
        $agent->setHistory($kept);
        $agent->setLoopLimits(new LoopLimits(maxIterations: 5, maxToolCalls: 5, deadline: microtime(true) + 30));

        // 4. Trace every agent event, stamped with the run's identity.
        $trace = new Trace($run->tenantId, $run->sessionId, $run->runId, $run->traceId, $run->userId, $run->roles);
        // The raw events are also kept for the page's step-by-step view.
        $agent->setEventHandler(function (string $event, mixed $data) use ($trace, &$events): void {
            $trace->record($event, is_array($data) ? $data : ['value' => is_object($data) ? get_class($data) : $data]);
            $events[] = ['event' => $event, 'data' => $data, 'timestamp' => microtime(true)];
        });

        try {
            $answer = $agent->chat($question);
        } finally {
            // Append only what this run added (question, tool calls, answer) to the full history.
            $added = array_slice($agent->getHistory(), count($kept));
            if ($added !== []) {
                if ($pin && ($added[0]['role'] ?? '') === 'user') {
                    $added[0]['pinned'] = true;
                }
                $stored = array_merge($stored, $added);
                $store->save($sessionId, $stored);
            }
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$keptCount = $run !== null ? count($run->contextData['messages']) : null;

example_page_start(
    'Harness',
    'Plugin tools, a validated run context, history trimmed to a token budget, loop limits and a trace around one agent.',
    $llmConfig
);
?>
<style>
    /* Page-local helpers. */
    .harness-question { margin-top: var(--space-4); }
    .message .status-badge { margin-left: var(--space-2); }
    .trace-time { color: var(--code-dim); display: inline-block; min-width: 4.5rem; }
</style>

<form method="POST" class="panel panel-request">
    <h2>Your request</h2>
    <div class="fields">
        <label class="field">
            <span>Tenant</span>
            <input type="text" name="tenant" value="<?= e($tenant) ?>">
        </label>
        <label class="field">
            <span>User</span>
            <input type="text" name="user" value="<?= e($userId) ?>">
        </label>
        <label class="field">
            <span>Role</span>
            <select name="role">
                <?php foreach (['operator' => 'Operator', 'supervisor' => 'Supervisor'] as $r => $label): ?>
                    <option value="<?= e($r) ?>" <?= $r === $role ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>History budget (tokens)</span>
            <input type="number" name="budget" min="50" max="4000" value="<?= e($budget) ?>">
        </label>
    </div>
    <label class="field harness-question">
        <span>Question</span>
        <textarea name="q" rows="2" placeholder="For example: Shift note: oven 2 runs hot. Or: is it a good day to load trucks in Lyon?"></textarea>
    </label>
    <div class="form-actions">
        <button type="submit" name="action" value="ask">Ask</button>
        <button type="submit" name="action" value="reset" class="secondary">Reset conversation</button>
        <label class="check"><input type="checkbox" name="pin"> Pin this message (always kept, whatever the budget)</label>
    </div>
</form>

<div class="grid-split">
    <div class="stack">
        <?php example_error($error); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if ($answer !== null): ?>
                <?= example_markdown($answer) ?>
            <?php else: ?>
                <p class="answer-empty">Ask a few questions, pin a shift note, then lower the budget: older messages are trimmed while the pinned note stays.</p>
            <?php endif; ?>
        </section>

        <section class="chat-container">
            <div class="chat-header"><h2>Stored conversation for tenant <?= e($tenant) ?></h2></div>
            <div class="chat-messages">
                <?php if (empty($stored)): ?>
                    <p class="message system">No messages yet.</p>
                <?php endif; ?>
                <?php foreach ($stored as $m): ?>
                    <?php if (!in_array($m['role'] ?? '', ['user', 'assistant'], true) || trim((string) ($m['content'] ?? '')) === '') { continue; } ?>
                    <div class="message <?= e($m['role']) ?>">
                        <strong><?= $m['role'] === 'user' ? 'You' : 'Assistant' ?><?php if (!empty($m['pinned'])): ?><span class="status-badge success">Pinned</span><?php endif; ?></strong>
                        <?= nl2br(e($m['content'])) ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <div class="stack">
        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($events, 'Ask something to see each step here.'); ?>
        </section>

        <section class="panel">
            <h2>Run context</h2>
            <table>
                <?php if ($run !== null): ?>
                    <tr><th>Run</th><td><code><?= e($run->runId) ?></code></td></tr>
                    <tr><th>Tenant</th><td><?= e($run->tenantId) ?></td></tr>
                    <tr><th>User</th><td><?= e($run->userId) ?></td></tr>
                    <tr><th>Roles</th><td><?= e(implode(', ', $run->roles)) ?></td></tr>
                    <tr><th>History</th><td><?= e($storedBefore) ?> stored messages, <?= e($keptCount) ?> sent to the model</td></tr>
                    <tr><th>Tokens</th><td><?= (int) $run->contextData['token_estimate'] ?> of <?= (int) $run->contextData['token_budget'] ?> (prompt included)</td></tr>
                <?php endif; ?>
                <tr><th>Plugins</th><td>
                    <?php foreach ($loaded as $m): ?>
                        <span class="status-badge success"><?= e("{$m->name} {$m->version}") ?></span>
                    <?php endforeach; ?>
                    <?= $loaded === [] ? 'None' : '' ?>
                </td></tr>
                <tr><th>Tools</th><td><code><?= e(implode(', ', array_map(fn(Tool $t) => $t->getName(), $tools)) ?: 'none') ?></code></td></tr>
            </table>
            <?php if ($run === null): ?>
                <p class="muted small">Ask something to create a run.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>Trace</h2>
            <?php if ($trace === null || $trace->getEvents() === []): ?>
                <p class="answer-empty">Events of the last run appear here, stamped with the run's identity.</p>
            <?php else: ?>
                <p class="panel-note">Trace <code><?= e($trace->getTraceId()) ?></code></p>
                <?php $t0 = $trace->getEvents()[0]['timestamp']; ?>
                <div class="log-box">
                    <?php foreach ($trace->getEvents() as $event): ?>
                        <?php
                        $d = $event['data'];
                        $detail = $d['name'] ?? $d['tool'] ?? ($d['function']['name'] ?? null);
                        ?>
                        <div class="log-item"><span class="trace-time">+<?= (int) round(($event['timestamp'] - $t0) * 1000) ?> ms</span> <?= e($event['type']) ?><?= is_string($detail) ? ' ' . e($detail) : '' ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php example_page_end(); ?>
