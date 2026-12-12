<?php

/**
 * NanoAgent Multi-Tenant Chat & Loop Limits Example
 *
 * Two companies (tenants) use the same app, the SAME FileMemory folder and
 * even the same session id. setRunContext() scopes the agent to a tenant, so
 * the memory driver is wrapped in TenantScopedMemory and each tenant only ever
 * loads its own conversation. Switch tenant with the selector and compare.
 *
 * The agent also has a ping_device tool for a plant with 10 devices. Ask it to
 * check every device with a low "max tool calls" and LoopLimits stops the run
 * with a message naming the limit that tripped.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Exceptions\AgentException;
use NanoAgent\Harness\Context\LoopLimits;
use NanoAgent\Memory\FileMemory;
use NanoAgent\Memory\TenantScopedMemory;
use NanoAgent\Tools\FunctionTool;

$tenants = ['acme' => 'Acme Foods', 'globex' => 'Globex Steel'];
$tenant = isset($_POST['tenant'], $tenants[$_POST['tenant']]) ? $_POST['tenant'] : 'acme';
$sessionId = trim($_POST['session'] ?? 'chat-1') ?: 'chat-1';
$maxToolCalls = max(1, min(50, (int) ($_POST['max_tools'] ?? 3)));
$deadlineSeconds = max(1, min(120, (int) ($_POST['deadline'] ?? 20)));
$message = trim($_POST['q'] ?? '');
$action = $_POST['action'] ?? '';

// ONE store for everybody: in production this is one PdoMemory table or one folder.
$storeDir = __DIR__ . '/memory/tenants';
$shared = new FileMemory($storeDir);

// Simulated plant devices; each tenant has its own floor.
$pinged = [];
$pingTool = new FunctionTool(
    name: 'ping_device',
    description: 'Check whether one plant device is online. Devices are PLC-01 to PLC-10.',
    parameters: [
        'type' => 'object',
        'properties' => ['device_id' => ['type' => 'string', 'description' => 'Device id, e.g. PLC-03']],
        'required' => ['device_id'],
    ],
    callable: function (array $args) use (&$pinged): string {
        $id = strtoupper(trim((string) ($args['device_id'] ?? '')));
        $pinged[] = $id;
        if (preg_match('/^PLC-(\d{2})$/', $id, $m) !== 1 || (int) $m[1] < 1 || (int) $m[1] > 10) {
            return "Unknown device $id";
        }
        return (int) $m[1] === 7 ? "$id is OFFLINE (no reply)" : "$id is online, " . (8 + (int) $m[1]) . ' ms';
    }
);

$error = null;
$llmConfig = null;
$limitHit = null;
$answer = null;
$agent = null;

try {
    if ($action === 'reset') {
        (new TenantScopedMemory($shared, $tenant))->clear($sessionId);
    }

    $configFile = __DIR__ . '/../NanoAgent/config.php';
    $config = file_exists($configFile) ? require $configFile : [];
    $llmConfig = [
        'provider' => $config['provider'] ?? 'groq',
        'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
        'api_key'  => $config['api_key']  ?? ''
    ] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: "You are the plant assistant of {$tenants[$tenant]}. Be brief. "
            . 'Use ping_device to check devices, one call per device.',
        tools: [$pingTool]
    );
    $agent->enableActivityLogging();

    // Scope to the tenant first: the shared store is then wrapped in TenantScopedMemory.
    $agent->setRunContext($tenant, $sessionId);
    $agent->setMemory($shared, $sessionId);
    $agent->setLoopLimits(new LoopLimits(
        maxIterations: 20,
        maxProviderCalls: 20,
        maxToolCalls: $maxToolCalls,
        deadline: microtime(true) + $deadlineSeconds
    ));

    if ($action === 'send' && $message !== '') {
        try {
            $answer = $agent->chat($message);
        } catch (AgentException $e) {
            if (!str_starts_with($e->getMessage(), 'Loop limits exceeded')) {
                throw $e;
            }
            $limitHit = $e->getMessage();
        }
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

// What each tenant holds under the SAME session id, read through its own scope.
$perTenant = [];
foreach ($tenants as $id => $label) {
    try {
        $perTenant[$id] = (new TenantScopedMemory($shared, $id))->load($sessionId);
    } catch (Throwable $e) {
        $perTenant[$id] = [];
    }
}
$files = is_dir($storeDir) ? glob($storeDir . '/*.json') : [];

/** Visible user/assistant turns only. */
$turns = static fn(array $history): array => array_values(array_filter(
    $history,
    static fn(array $m): bool => in_array($m['role'] ?? '', ['user', 'assistant'], true)
        && trim((string) ($m['content'] ?? '')) !== ''
));

example_page_start(
    'Multi-tenant chat and loop limits',
    'Two tenants share one memory store and the same session id, yet each sees only its own conversation. Loop limits stop a run that calls too many tools.',
    $agent ?? $llmConfig
);
?>

<form method="post" class="panel panel-request">
    <h2>Chat as a tenant</h2>
    <p class="panel-note">Tell one tenant something, switch tenant with the same session id and ask for it back. Ask it to ping all 10 devices with a low tool-call limit to see LoopLimits stop the run.</p>
    <div class="fields">
        <label class="field">
            <span>Tenant</span>
            <select name="tenant">
                <?php foreach ($tenants as $id => $label): ?>
                    <option value="<?= e($id) ?>" <?= $id === $tenant ? 'selected' : '' ?>><?= e("$label ($id)") ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>Session id</span>
            <input type="text" name="session" value="<?= e($sessionId) ?>">
        </label>
        <label class="field">
            <span>Max tool calls</span>
            <input type="number" name="max_tools" min="1" max="50" value="<?= e($maxToolCalls) ?>">
        </label>
        <label class="field">
            <span>Deadline in seconds</span>
            <input type="number" name="deadline" min="1" max="120" value="<?= e($deadlineSeconds) ?>">
        </label>
    </div>
    <div class="fields">
        <label class="field">
            <span>Message</span>
            <input type="text" name="q" placeholder="My order number is A-17. / What is my order number? / Ping all 10 devices.">
        </label>
    </div>
    <div class="form-actions">
        <button type="submit" name="action" value="send">Send</button>
        <button type="submit" name="action" value="reset" class="secondary">Clear <?= e($tenants[$tenant]) ?> history</button>
    </div>
</form>

<?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

<?php if ($limitHit !== null): ?>
    <div class="notice" role="status">
        <strong>Stopped by LoopLimits.</strong> <?= e($limitHit) ?>
        <br>Devices pinged before the stop: <?= e(implode(', ', $pinged) ?: 'none') ?>
        <?php if ($pinged === []): ?>
            <br><span class="muted">The model asked for more tool calls in one batch than the limit allows, so the whole batch was refused before any device was contacted.</span>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="grid-split">
    <section class="panel">
        <h2><?= e($tenants[$tenant]) ?>, session <code><?= e($sessionId) ?></code></h2>
        <?php $mine = $turns($perTenant[$tenant]); ?>
        <?php if ($mine === []): ?>
            <p class="answer-empty">No messages yet for this tenant. Tell it something, then switch tenant.</p>
        <?php else: ?>
            <div class="chat-messages">
                <?php foreach ($mine as $m): ?>
                    <div class="message <?= e($m['role']) ?>">
                        <strong><?= $m['role'] === 'user' ? 'You' : 'Assistant' ?></strong>
                        <?php if ($m['role'] === 'assistant'): ?>
                            <?= example_markdown((string) $m['content']) ?>
                        <?php else: ?>
                            <div><?= nl2br(e($m['content'])) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="stack">
        <section class="panel">
            <h2>Same session id, per tenant</h2>
            <div class="stack">
            <table>
                <thead><tr><th>Tenant</th><th class="num">Stored messages</th><th>Last message</th></tr></thead>
                <tbody>
                <?php foreach ($tenants as $id => $label): ?>
                    <?php $t = $turns($perTenant[$id]); $last = end($t); ?>
                    <tr>
                        <td><span class="status-badge <?= $id === $tenant ? 'success' : 'skipped' ?>"><?= e($id) ?><?= $id === $tenant ? ', current' : '' ?></span></td>
                        <td class="num"><?= count($perTenant[$id]) ?></td>
                        <td><?php if ($last): $c = (string) $last['content']; echo e(strlen($c) > 60 ? preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($c, 0, 60)) . '…' : $c); else: ?><span class="muted">none</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="small muted">Files in the shared store <code>examples/memory/tenants/</code>, one per tenant and session key:</p>
            <?php if ($files === []): ?>
                <p class="small muted">Empty.</p>
            <?php else: ?>
                <div class="log-box">
                    <?php foreach ($files as $file): ?>
                        <div class="log-item"><?= e(basename($file)) ?> (<?= filesize($file) ?> bytes)</div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
        </section>

        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($agent !== null ? $agent->getActivityEvents() : [], 'Send a message to see memory loads, tool calls and saves.'); ?>
        </section>
    </div>
</div>

<?php example_page_end(); ?>
