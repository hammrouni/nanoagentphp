<?php

/**
 * NanoAgent Middleware Example
 *
 * A support assistant whose every LLM call goes through a middleware stack:
 * PII scrubbing, logging, a response cache that persists across page loads,
 * a cost budget, fallback to a backup provider, retry with backoff and a rate
 * limit. Toggle each interceptor, simulate a provider outage, and see what
 * each one did to your request.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

// After the autoloader: the session holds the budget object between requests.
session_start();

use NanoAgent\Agent;
use NanoAgent\Contracts\Interceptor;
use NanoAgent\Contracts\Provider;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Interceptors\BudgetStopInterceptor;
use NanoAgent\Interceptors\FallbackInterceptor;
use NanoAgent\Interceptors\LoggingInterceptor;
use NanoAgent\Interceptors\PiiScrubInterceptor;
use NanoAgent\Interceptors\RateLimitInterceptor;
use NanoAgent\Interceptors\ResponseCacheInterceptor;
use NanoAgent\Interceptors\RetryInterceptor;

/**
 * A minimal file-backed cache with PSR-16 style get()/set(). Any object with
 * these two methods (Redis, APCu, a real PSR-16 library) plugs into
 * ResponseCacheInterceptor the same way.
 */
final class FileCache
{
    public function __construct(private string $dir)
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function get(string $key, $default = null)
    {
        $file = $this->dir . '/' . $key . '.json';
        if (!is_file($file)) {
            return $default;
        }
        $entry = json_decode((string) file_get_contents($file), true);
        if (!is_array($entry) || ($entry['expires'] !== null && $entry['expires'] < time())) {
            @unlink($file);
            return $default;
        }
        return $entry['value'];
    }

    public function set(string $key, $value, $ttl = null): bool
    {
        $entry = ['expires' => $ttl === null ? null : time() + (int) $ttl, 'value' => $value];
        return file_put_contents($this->dir . '/' . $key . '.json', json_encode($entry), LOCK_EX) !== false;
    }

    public function clear(): void
    {
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            @unlink($file);
        }
    }
}

/**
 * Wraps the real provider and fails the first N calls with a 503, to simulate
 * an outage. Counts every call so the page can show retry attempts.
 */
final class OutageSimulator implements Provider
{
    public int $calls = 0;

    /**
     * @param string $model Exposed as a `model` property: Agent reads it to price usage.
     */
    public function __construct(private Provider $inner, private int $failFirst, public string $model = '') {}

    public function send(array $messages, array $tools = []): array
    {
        $this->fail();
        return $this->inner->send($messages, $tools);
    }

    public function stream(array $messages, callable $onToken, array $tools = []): array
    {
        $this->fail();
        return $this->inner->stream($messages, $onToken, $tools);
    }

    private function fail(): void
    {
        $this->calls++;
        if ($this->calls <= $this->failFirst) {
            throw new ProviderException('503 Service Unavailable (simulated outage)', 503);
        }
    }
}

/**
 * A custom interceptor: records the last user message the provider actually
 * received. Registered innermost, so it sees the request after every other
 * interceptor has changed it.
 */
final class RequestInspector implements Interceptor
{
    public ?string $received = null;

    public function onSend(array $messages, array $tools, callable $next): array
    {
        $this->record($messages);
        return $next();
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        $this->record($messages);
        return $next();
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $next();
    }

    private function record(array $messages): void
    {
        foreach (array_reverse($messages) as $message) {
            if (($message['role'] ?? '') === 'user') {
                $this->received = (string) $message['content'];
                return;
            }
        }
    }
}

// --- Form input ---------------------------------------------------------------

$interceptors = [
    'pii'       => ['PiiScrubInterceptor', 'Replaces SSNs, emails and card numbers before the request leaves the server.'],
    'logging'   => ['LoggingInterceptor', 'Writes one log line per LLM call: duration, tokens, errors.'],
    'cache'     => ['ResponseCacheInterceptor', 'Answers a repeated question from a file cache (1 hour) without calling the model.'],
    'budget'    => ['BudgetStopInterceptor', 'Caps what this browser session may spend; once the cap is reached, further calls are refused.'],
    'fallback'  => ['FallbackInterceptor', 'If the primary provider keeps failing, sends the request to the backup provider.'],
    'retry'     => ['RetryInterceptor', 'Retries a failed call up to 2 times with backoff.'],
    'ratelimit' => ['RateLimitInterceptor', 'At most 10 LLM calls per minute in this PHP process; waits up to 5 s for room.'],
];
$outages = [
    'none' => 'No outage',
    'twice' => 'Primary fails the first 2 calls (a short blip)',
    'down' => 'Primary is down (every call fails)',
];

$submitted = isset($_GET['q']);
$question = $_GET['q'] ?? "Hi, I'm Jane (jane.doe@example.com, SSN 123-45-6789). My website went down after I changed my DNS records yesterday. What should I check?";
$enabled = $submitted ? array_values(array_intersect(array_keys($interceptors), (array) ($_GET['use'] ?? []))) : array_keys($interceptors);
$outage = isset($_GET['outage'], $outages[$_GET['outage']]) ? $_GET['outage'] : 'none';
$costCap = isset($_GET['cap']) && is_numeric($_GET['cap']) && (float) $_GET['cap'] > 0 ? (float) $_GET['cap'] : 0.01;
$on = fn(string $name): bool => in_array($name, $enabled, true);

$cache = new FileCache(__DIR__ . '/memory/cache');
if (isset($_GET['clear_cache'])) {
    $cache->clear();
}

// --- Build the agent and run the request --------------------------------------

$answer = null;
$error = null;
$logLines = [];
$report = [];

try {
    $configFile = __DIR__ . '/../NanoAgent/config.php';
    $config = file_exists($configFile) ? require $configFile : [];
    $llmConfig = [
        'provider' => $config['provider'] ?? 'groq',
        'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
        'api_key'  => $config['api_key']  ?? ''
    ] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint
    // Optional second provider in config.php: 'fallback' => ['provider' => ..., 'model' => ..., 'api_key' => ...]
    $backupConfig = is_array($config['fallback'] ?? null) ? $config['fallback'] : $llmConfig;
    $hasOwnBackup = is_array($config['fallback'] ?? null);

    $primary = new OutageSimulator(
        Agent::providerFromConfig($llmConfig),
        ['none' => 0, 'twice' => 2, 'down' => PHP_INT_MAX][$outage],
        $llmConfig['model']
    );

    $agent = new Agent(
        llm: $primary,
        systemPrompt: "You are the support assistant of Acme Hosting. Answer in at most 4 short sentences. "
            . "Never repeat personal data such as emails or ID numbers back to the user."
    );
    $agent->enableActivityLogging();

    // Prices for the budget come from the Agent's rate table. Models missing
    // from the built-in table would cost 0, so register a rate for them.
    $model = $llmConfig['model'];
    $demoRate = $agent->rateTable()->rateFor($model) === null;
    if ($demoRate) {
        $agent->rateTable()->setRate($model, 0.0005, 0.0015); // USD per 1K input / output tokens
    }

    // Interceptors, in the recommended order (first = outermost).
    $stack = [];
    if ($on('pii')) {
        $stack[] = new PiiScrubInterceptor([
            '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/' => '[EMAIL]',
            '/\b(?:\d[ -]?){13,16}\b/' => '[CARD]',
        ]);
    }
    if ($on('logging')) {
        $stack[] = new LoggingInterceptor(function (string $level, string $message, array $context) use (&$logLines): void {
            $logLines[] = strtoupper($level) . '  ' . $message;
        });
    }
    if ($on('cache')) {
        $stack[] = $cacheInterceptor = new ResponseCacheInterceptor($cache, ttlSeconds: 3600, keyPrefix: 'support.');
    }
    if ($on('budget')) {
        // One budget per browser session: the same object (and its running total) is
        // kept in $_SESSION, like you would keep one per user or per conversation.
        $budget = $_SESSION['middleware_budget'] ?? null;
        if (!$budget instanceof BudgetStopInterceptor || $budget->getMaxCostUsd() !== $costCap || isset($_GET['reset_budget'])) {
            $budget = new BudgetStopInterceptor(maxCostUsd: $costCap, rateTable: $agent->rateTable(), model: $model);
        }
        $stack[] = $budget;
    }
    if ($on('fallback')) {
        $stack[] = $fallback = new FallbackInterceptor([Agent::providerFromConfig($backupConfig)]);
    }
    if ($on('retry')) {
        $stack[] = new RetryInterceptor(maxRetries: 2, baseDelayMs: 300, maxDelayMs: 1000);
    }
    if ($on('ratelimit')) {
        $stack[] = $rateLimit = new RateLimitInterceptor(maxRequests: 10, perSeconds: 60, maxWaitSeconds: 5);
    }
    $stack[] = $inspector = new RequestInspector(); // innermost: sees what goes to the primary provider
    $agent->middleware(...$stack);

    if ($submitted) {
        try {
            $answer = $agent->chat($question);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        // What each interceptor did on this request.
        if ($on('pii')) {
            $changed = $inspector->received !== null && $inspector->received !== $question;
            $report['pii'] = $inspector->received === null
                ? ['success', 'ran; answer came from cache']
                : ($changed ? ['success', 'personal data replaced'] : ['skipped', 'nothing to scrub']);
        }
        if ($on('logging')) {
            $report['logging'] = ['success', count($logLines) . ' line(s) logged'];
        }
        if (isset($cacheInterceptor)) {
            $report['cache'] = $cacheInterceptor->getHits() > 0 ? ['success', 'hit: no model call'] : ['skipped', 'miss: answer stored'];
        }
        if (isset($budget)) {
            $_SESSION['middleware_budget'] = $budget;
            $spent = sprintf('$%.6f of $%s spent this session', $budget->getTotalCostUsd(), rtrim(rtrim(number_format($costCap, 10, '.', ''), '0'), '.'));
            if ($error !== null && str_contains($error, 'budget')) {
                $report['budget'] = ['error', "$spent: request refused"];
            } elseif ($budget->isExceeded()) {
                $report['budget'] = ['error', "$spent: cap reached, the next call will be refused"];
            } else {
                $report['budget'] = ['success', $spent];
            }
        }
        if (isset($fallback)) {
            $served = $fallback->getLastServedBy();
            $report['fallback'] = $served === null
                ? ['skipped', 'not reached']
                : ($served === 'primary' ? ['skipped', 'primary answered'] : ['success', "served by backup ($served)"]);
        }
        if ($on('retry')) {
            $retries = max(0, $primary->calls - 1);
            $report['retry'] = $primary->calls === 0
                ? ['skipped', 'not reached']
                : [$retries > 0 ? 'success' : 'skipped', $retries . ' retr' . ($retries === 1 ? 'y' : 'ies')];
        }
        if (isset($rateLimit)) {
            $report['ratelimit'] = ['success', sprintf(
                '%d call(s) in window, waited %.1f s',
                $rateLimit->getRequestsInWindow(),
                $rateLimit->getTotalWaitSeconds()
            )];
        }
    }
} catch (Throwable $e) {
    $error = 'Init error: ' . $e->getMessage();
}

$usage = isset($agent) ? $agent->usage() : null;

example_page_start(
    'Middleware',
    'A support assistant whose model calls pass through a stack of interceptors. Turn them on or off, simulate an outage, and see what each one did.',
    $llmConfig ?? null
);
?>
<form method="GET" class="panel panel-request">
    <h2>Customer message</h2>
    <label class="field">
        <span>Message</span>
        <textarea name="q" rows="3" placeholder="Ask the support assistant"><?= e($question) ?></textarea>
    </label>

    <div class="tool-picker is-ordered">
        <span class="field-label">Interceptors</span>
        <p class="panel-note">Registered in this order: the first one wraps all the others. A custom <code>RequestInspector</code> is always added last.</p>
        <?php foreach ($interceptors as $key => [$class, $description]): ?>
            <label class="tool-option">
                <input type="checkbox" name="use[]" value="<?= e($key) ?>" <?= $on($key) ? 'checked' : '' ?>>
                <span class="tool-text">
                    <span class="tool-line">
                        <span class="tool-name"><code><?= e($class) ?></code></span>
                        <?php if (isset($report[$key])): ?>
                            <span class="status-badge <?= e($report[$key][0]) ?>"><?= e($report[$key][1]) ?></span>
                        <?php elseif ($submitted): ?>
                            <span class="status-badge skipped"><?= $on($key) ? 'On' : 'Off' ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="tool-desc"><?= e($description) ?></span>
                </span>
            </label>
        <?php endforeach; ?>
    </div>

    <div class="fields">
        <label class="field">
            <span>Primary provider</span>
            <select name="outage">
                <?php foreach ($outages as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= $outage === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <small>Simulates a 503 outage to exercise retry and fallback.</small>
        </label>
        <label class="field">
            <span>Cost cap (USD)</span>
            <input type="number" name="cap" step="any" min="0" value="<?= e($costCap) ?>">
            <small>Used by <code>BudgetStopInterceptor</code> for this browser session.</small>
        </label>
    </div>

    <div class="form-actions">
        <button type="submit">Send message</button>
        <label class="check"><input type="checkbox" name="clear_cache" value="1"> Clear the response cache first</label>
        <label class="check"><input type="checkbox" name="reset_budget" value="1"> Reset the session budget</label>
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
                <p class="answer-empty"><?= $submitted ? 'No answer: the run stopped before the model replied.' : 'Send the message to run it through the middleware.' ?></p>
            <?php endif; ?>
        </section>

        <?php if ($submitted && isset($inspector)): ?>
            <section class="panel">
                <h2>What the provider received</h2>
                <p class="panel-note">Recorded by a custom interceptor registered last (innermost), so it sees the request exactly as it was sent.</p>
                <div class="response-box"><?= $inspector->received === null
                    ? 'Nothing: the answer came from the cache, so no request left the server.'
                    : e($inspector->received) ?></div>
            </section>
        <?php endif; ?>
    </div>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline(isset($agent) ? $agent->getActivityEvents() : [], 'Send the message to see each step here.'); ?>
    </section>
</div>

<div class="grid-split-inv">
    <section class="panel">
        <h2>Usage</h2>
        <?php if ($submitted && $usage !== null && isset($primary)): ?>
            <table>
                <tr><th>Tokens in</th><td class="num"><?= e(number_format($usage->inputTokens)) ?></td></tr>
                <tr><th>Tokens out</th><td class="num"><?= e(number_format($usage->outputTokens)) ?></td></tr>
                <tr><th>Estimated cost</th><td class="num">$<?= e(number_format($usage->estimatedCost, 6)) ?></td></tr>
                <tr><th>Primary provider calls</th><td class="num"><?= e($primary->calls) ?></td></tr>
            </table>
        <?php else: ?>
            <p class="answer-empty">Shown after you send a message.</p>
        <?php endif; ?>
        <?php if (!empty($demoRate)): ?>
            <p class="muted small">Your model is not in the built-in rate table, so this example registers $0.0005 / $0.0015 per 1K tokens for it with <code>rateTable()->setRate()</code>.</p>
        <?php endif; ?>
        <?php if (isset($hasOwnBackup) && !$hasOwnBackup): ?>
            <p class="muted small">No <code>'fallback'</code> provider in config.php, so the backup uses the same provider and key as the primary. Add <code>'fallback' => ['provider' => ..., 'model' => ..., 'api_key' => ...]</code> to use a different one.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Middleware log</h2>
        <p class="panel-note">Lines written by <code>LoggingInterceptor</code>, one per model call.</p>
        <?php if ($logLines === []): ?>
            <p class="answer-empty"><?= $on('logging') ? 'No calls logged yet.' : 'LoggingInterceptor is off.' ?></p>
        <?php else: ?>
            <div class="log-box"><?php foreach ($logLines as $line): ?><div class="log-item"><?= e($line) ?></div><?php endforeach; ?></div>
        <?php endif; ?>
    </section>
</div>

<?php example_page_end(); ?>
