<?php

/**
 * NanoAgent Memory Chat Example
 *
 * Demonstrates persistent conversation history. A memory driver attached to
 * the agent loads and saves the conversation automatically. Use the selector
 * to compare drivers:
 *   - FileMemory:  history survives page reloads and server restarts.
 *   - ArrayMemory: history lives only for the current request, so the agent
 *                  forgets everything on the next page load.
 *
 * Other drivers plug in the same way, e.g. PdoMemory::sqlite(__DIR__ . '/memory/chat.sqlite')
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Contracts\Memory;
use NanoAgent\Memory\ArrayMemory;
use NanoAgent\Memory\FileMemory;

// One shared conversation for the demo; in a real app use a user or chat id.
$sessionId = 'demo';

// Selected driver travels in the query string so every form keeps it.
$drivers = [
    'file'  => 'FileMemory (persistent)',
    'array' => 'ArrayMemory (current request only)',
];
$driver = isset($_GET['driver'], $drivers[$_GET['driver']]) ? $_GET['driver'] : 'file';
$selfUrl = $_SERVER['PHP_SELF'] . '?driver=' . urlencode($driver);

$memory = match ($driver) {
    'array' => new ArrayMemory(),
    default => new FileMemory(__DIR__ . '/memory'),
};

// 1. Initialize the Agent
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
        systemPrompt: "You are a helpful assistant with a perfect long-term memory."
    );

    $agent->enableActivityLogging();

    // 2. Attach memory: loads any stored history and saves after every chat() call.
    $agent->setMemory($memory, $sessionId);

} catch (Throwable $e) {
    $error = "Init error: " . $e->getMessage();
}

// Handle Reset
if (isset($_POST['reset']) && isset($agent)) {
    $agent->clearHistory();
    header("Location: " . $selfUrl);
    exit;
}

// 3. Handle Message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['message'])) {
    $userMessage = trim($_POST['message']);

    try {
        if (isset($agent)) {
            // History is persisted automatically once the reply is complete.
            $agent->chat($userMessage);
        }
    } catch (Throwable $e) {
        $error = "Chat error: " . $e->getMessage();
    }
}

$history = isset($agent) ? $agent->getHistory() : [];
$error = $error ?? null;

example_page_start(
    'Memory chat',
    $driver === 'array'
        ? 'ArrayMemory keeps history only for the current request, so the agent forgets it on the next message.'
        : 'FileMemory loads the conversation before each message and saves it after, so it survives reloads and restarts.',
    $agent ?? $llmConfig ?? null
);
?>

<div class="grid-split">
    <div class="chat-container">
        <div class="chat-header">
            <form method="get" class="input-group">
                <label class="check" for="driver">Memory driver</label>
                <select id="driver" name="driver" onchange="this.form.submit()">
                    <?php foreach ($drivers as $value => $label): ?>
                        <option value="<?= e($value) ?>" <?= $value === $driver ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button type="submit" class="secondary">Switch</button></noscript>
            </form>
            <form method="post" action="<?= e($selfUrl) ?>">
                <button type="submit" name="reset" value="1" class="secondary">Clear memory</button>
            </form>
        </div>

        <div class="chat-messages" id="messages">
            <?php if (empty($history)): ?>
                <div class="message system">Memory is empty. Tell the assistant something, reload the page, then ask about it.</div>
            <?php endif; ?>

            <?php foreach ($history as $msg): ?>
                <?php if (!in_array($msg['role'], ['user', 'assistant'], true) || ($msg['content'] ?? '') === '') continue; ?>
                <div class="message <?= e($msg['role']) ?>">
                    <strong><?= $msg['role'] === 'user' ? 'You' : 'Assistant' ?></strong>
                    <?php if ($msg['role'] === 'assistant'): ?>
                        <?= example_markdown((string) $msg['content']) ?>
                    <?php else: ?>
                        <div><?= nl2br(e($msg['content'])) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="chat-input">
            <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>
            <form method="post" action="<?= e($selfUrl) ?>" class="input-group">
                <input type="text" name="message" placeholder="Tell me something to remember, or ask what I remember" required autofocus autocomplete="off">
                <button type="submit">Send</button>
            </form>
        </div>
    </div>

    <section class="panel">
        <h2>What the agent did</h2>
        <p class="panel-note">This request only. Memory load and save show how history moves between requests.</p>
        <?php example_timeline(isset($agent) ? $agent->getActivityEvents() : [], 'Send a message to see the memory load, the model call and the save.'); ?>
    </section>
</div>

<script>
    const m = document.getElementById('messages');
    m.scrollTop = m.scrollHeight;
</script>

<?php example_page_end(); ?>
