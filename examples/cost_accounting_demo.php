<?php

/**
 * NanoAgent Cost Accounting Example
 *
 * A chat that shows what every turn costs. Each provider response is turned
 * into a UsageEntry (tokens + estimated cost), the Agent rolls them up in
 * Agent::usage(), and this page keeps a running total for the conversation.
 *
 * Prices come from the Agent's RateTable (USD per 1K tokens). If your model
 * is not in the built-in table its cost is $0, so the page lets you enter
 * the vendor's price (per 1M tokens, as vendors publish it) and applies it
 * with $agent->rateTable()->setRate().
 */

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Usage\RateTable;
use NanoAgent\Usage\UsageEntry;

$state = $_SESSION['cost_demo'] ?? ['history' => [], 'turns' => [], 'rates' => []];

if (isset($_POST['reset'])) {
    $state['history'] = [];
    $state['turns'] = [];
    $_SESSION['cost_demo'] = $state;
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint
$model = $llmConfig['model'];

// Prices the user entered for this model, in USD per 1M tokens (how vendors publish them).
if (isset($_POST['save_rates'])) {
    $in = (float) ($_POST['rate_in'] ?? 0);
    $out = (float) ($_POST['rate_out'] ?? 0);
    if ($in > 0 || $out > 0) {
        $state['rates'][$model] = ['in' => $in, 'out' => $out];
    } else {
        unset($state['rates'][$model]);
    }
    $_SESSION['cost_demo'] = $state;
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$error = null;
$requestUsage = null;
$usageEvents = [];
$events = [];   // every event, in ActivityLogger's shape, for the timeline

try {
    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: 'You are a helpful assistant. Keep answers short.'
    );

    // Apply the user's price: the RateTable takes USD per 1K tokens, so divide the per-1M price by 1000.
    if (isset($state['rates'][$model])) {
        $agent->rateTable()->setRate($model, $state['rates'][$model]['in'] / 1000, $state['rates'][$model]['out'] / 1000);
    }

    // Every provider response emits a ('usage', UsageEntry) event.
    $agent->setEventHandler(function (string $event, $data) use (&$usageEvents, &$events): void {
        $events[] = ['event' => $event, 'data' => $data, 'timestamp' => microtime(true)];
        if ($event === 'usage' && $data instanceof UsageEntry) {
            $usageEvents[] = $data;
        }
    });

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && trim($_POST['message'] ?? '') !== '') {
        $agent->setHistory($state['history']);
        $agent->chat(trim($_POST['message']));
        $state['history'] = $agent->getHistory();

        foreach ($usageEvents as $entry) {
            $state['turns'][] = [
                'in' => $entry->promptTokens,
                'out' => $entry->completionTokens,
                'total' => $entry->totalTokens,
                'cost' => $entry->estimatedCost,
                'model' => $entry->model,
                'provider' => $entry->provider,
            ];
        }
        $requestUsage = $agent->usage();
        $_SESSION['cost_demo'] = $state;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

// Rate actually used for this model (built-in table or the user's price).
$rate = isset($agent) ? $agent->rateTable()->rateFor($model) : (new RateTable())->rateFor($model);
$rateSource = isset($state['rates'][$model]) ? 'your price' : ($rate !== null ? 'built-in table' : null);

$totals = ['in' => 0, 'out' => 0, 'total' => 0, 'cost' => 0.0];
foreach ($state['turns'] as $turn) {
    $totals['in'] += $turn['in'];
    $totals['out'] += $turn['out'];
    $totals['total'] += $turn['total'];
    $totals['cost'] += $turn['cost'];
}
$last = $state['turns'] === [] ? null : $state['turns'][array_key_last($state['turns'])];
$money = static fn(float $v): string => '$' . number_format($v, 6);

example_page_start(
    'Cost accounting',
    'Chat with the model and watch the tokens and cost of every turn add up. Prices come from the agent\'s RateTable; set your own if your model is not in it.',
    $llmConfig
);
?>

<?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

<form method="post" class="panel">
    <h2>Price for <code><?= e($model) ?></code></h2>
    <?php if ($rate === null): ?>
        <div class="notice" role="status">
            This model is not in the rate table, so every turn is counted as <strong>$0</strong>.
            Tokens are still counted. Enter your vendor's price to see real costs.
        </div>
    <?php else: ?>
        <p>
            <span class="status-badge success">Source: <?= e($rateSource) ?></span>
            Input <code>$<?= rtrim(rtrim(number_format($rate['input'], 6), '0'), '.') ?></code>
            and output <code>$<?= rtrim(rtrim(number_format($rate['output'], 6), '0'), '.') ?></code> per 1K tokens
            ($<?= number_format($rate['input'] * 1000, 2) ?> and $<?= number_format($rate['output'] * 1000, 2) ?> per 1M).
        </p>
    <?php endif; ?>
    <div class="fields">
        <label class="field">
            <span>Input, USD per 1M tokens</span>
            <input type="number" step="any" min="0" name="rate_in" placeholder="e.g. 0.59"
                   value="<?= isset($state['rates'][$model]) ? e((string) $state['rates'][$model]['in']) : '' ?>">
        </label>
        <label class="field">
            <span>Output, USD per 1M tokens</span>
            <input type="number" step="any" min="0" name="rate_out" placeholder="e.g. 0.79"
                   value="<?= isset($state['rates'][$model]) ? e((string) $state['rates'][$model]['out']) : '' ?>">
        </label>
    </div>
    <div class="form-actions">
        <button type="submit" name="save_rates" value="1" class="secondary">Set price</button>
        <span class="small muted">Applied with <code>$agent-&gt;rateTable()-&gt;setRate('<?= e($model) ?>', $in / 1000, $out / 1000)</code>. Leave both empty to use the built-in table.</span>
    </div>
</form>

<div class="grid-split">
    <div class="chat-container">
        <div class="chat-header">
            <h2>Conversation</h2>
            <form method="post">
                <button type="submit" name="reset" value="1" class="secondary">Clear conversation</button>
            </form>
        </div>
        <div class="chat-messages" id="messages">
            <?php if ($state['history'] === []): ?>
                <div class="message system">Ask something. Each answer adds a row to the usage table.</div>
            <?php endif; ?>
            <?php foreach ($state['history'] as $msg): ?>
                <?php if (in_array($msg['role'], ['user', 'assistant'], true) && ($msg['content'] ?? '') !== ''): ?>
                    <div class="message <?= e($msg['role']) ?>">
                        <strong><?= $msg['role'] === 'user' ? 'You' : 'Assistant' ?></strong>
                        <?php if ($msg['role'] === 'assistant'): ?>
                            <?= example_markdown((string) $msg['content']) ?>
                        <?php else: ?>
                            <div><?= nl2br(e($msg['content'])) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="chat-input">
            <form method="post" class="input-group">
                <input type="text" name="message" placeholder="Ask a question" required autofocus autocomplete="off">
                <button type="submit">Send</button>
            </form>
        </div>
    </div>

    <div class="stack">
        <section class="panel">
            <h2>Conversation total</h2>
            <table>
                <tbody>
                    <tr><th>Input tokens</th><td class="num"><?= number_format($totals['in']) ?></td></tr>
                    <tr><th>Output tokens</th><td class="num"><?= number_format($totals['out']) ?></td></tr>
                    <tr><th>Total tokens</th><td class="num"><?= number_format($totals['total']) ?></td></tr>
                    <tr><th>Estimated cost</th><td class="num"><strong><?= e($money($totals['cost'])) ?></strong></td></tr>
                </tbody>
            </table>
            <?php if ($requestUsage !== null): ?>
                <p class="small muted">This request, from <code>$agent-&gt;usage()</code>:
                    <?= $requestUsage->inputTokens ?> in, <?= $requestUsage->outputTokens ?> out,
                    <?= e($money($requestUsage->estimatedCost)) ?>.</p>
            <?php endif; ?>
            <?php if ($last !== null && $rate !== null): ?>
                <p class="small muted">Last turn: <?= $last['in'] ?> / 1000 × <?= $rate['input'] ?>
                    + <?= $last['out'] ?> / 1000 × <?= $rate['output'] ?>
                    = <?= e($money($last['cost'])) ?></p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($events, 'Send a message to see the model call and its usage.'); ?>
        </section>
    </div>
</div>

<section class="panel">
    <h2>Usage per response</h2>
    <p class="panel-note">One row per <code>UsageEntry</code> event.</p>
    <?php if ($state['turns'] === []): ?>
        <p class="answer-empty">No responses yet.</p>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead><tr><th class="num">Turn</th><th>Model</th><th class="num">Input</th><th class="num">Output</th><th class="num">Total</th><th class="num">Cost</th></tr></thead>
                <tbody>
                <?php foreach ($state['turns'] as $i => $turn): ?>
                    <tr>
                        <td class="num"><?= $i + 1 ?></td>
                        <td><?= e($turn['model'] . ' (' . $turn['provider'] . ')') ?></td>
                        <td class="num"><?= number_format($turn['in']) ?></td>
                        <td class="num"><?= number_format($turn['out']) ?></td>
                        <td class="num"><?= number_format($turn['total']) ?></td>
                        <td class="num"><?= e($money($turn['cost'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="small muted">Input tokens grow every turn: the whole conversation is sent to the model again each time. Costs are counted at the price in effect when the answer arrived.</p>
    <?php endif; ?>
</section>

<script>
    const messages = document.getElementById('messages');
    messages.scrollTop = messages.scrollHeight;
</script>

<?php example_page_end(); ?>
