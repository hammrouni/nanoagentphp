<?php

/**
 * NanoAgent web chat.
 *
 * A conversation kept in the PHP session. Each request gives the agent the
 * turns so far with setHistory(), sends the new message with chat(), and
 * stores the reply. The timeline shows what the last reply took.
 */

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;

// Ensure the history array exists in the session.
if (!isset($_SESSION['history'])) {
    $_SESSION['history'] = [];
}

// Handle request to reset the conversation history.
if (isset($_POST['reset'])) {
    $_SESSION['history'] = [];
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$error = null;

// Load LLM configuration from the global config.php file.
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? '',
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

try {
    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: 'You are a helpful and witty web assistant. Return answers in Markdown.'
    );
    $agent->enableActivityLogging();
} catch (Throwable $e) {
    $error = 'Agent initialization failed: ' . $e->getMessage();
}

// Process user input from the chat form.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['message'])) {
    $userMessage = trim((string) $_POST['message']);

    // 1. Give the agent the conversation so far (user/assistant turns only;
    //    error notes shown on the page are not part of the conversation).
    if (isset($agent)) {
        $agent->setHistory(array_values(array_filter(
            $_SESSION['history'],
            fn(array $m) => in_array($m['role'], ['user', 'assistant'], true)
        )));
    }

    // 2. Persist the user message to history.
    $_SESSION['history'][] = ['role' => 'user', 'content' => $userMessage];

    try {
        if (isset($agent)) {
            // 3. Query the agent.
            $response = $agent->chat($userMessage);

            // 4. Persist the agent's response to history.
            $_SESSION['history'][] = ['role' => 'assistant', 'content' => $response];
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        $_SESSION['history'][] = ['role' => 'system', 'content' => 'Error: ' . $e->getMessage()];
    }
}

$labels = ['user' => 'You', 'assistant' => 'Assistant', 'system' => 'Note'];

example_page_start(
    'Chat',
    'A conversation kept in the PHP session. Each message is sent with the earlier turns, so the model remembers what was said.',
    $agent ?? $llmConfig
);
?>

<?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

<div class="grid-split">
    <div class="chat-container">
        <div class="chat-header">
            <h2>Conversation</h2>
            <form method="post">
                <button type="submit" name="reset" value="1" class="secondary">Clear conversation</button>
            </form>
        </div>

        <div class="chat-messages" id="messages">
            <?php if (empty($_SESSION['history'])): ?>
                <div class="message system">No messages yet. Say hello, then ask a follow-up that depends on your first message.</div>
            <?php endif; ?>

            <?php foreach ($_SESSION['history'] as $msg): ?>
                <?php $role = in_array($msg['role'], ['user', 'assistant', 'system'], true) ? $msg['role'] : 'system'; ?>
                <div class="message <?= e($role) ?>">
                    <?php if ($role !== 'system'): ?>
                        <div class="small muted"><?= e($labels[$role]) ?></div>
                    <?php endif; ?>
                    <?php if ($role === 'assistant'): ?>
                        <?= example_markdown((string) $msg['content']) ?>
                    <?php else: ?>
                        <?= nl2br(e($msg['content'])) ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="chat-input">
            <form method="post" class="input-group">
                <input type="text" name="message" placeholder="Type a message" aria-label="Message" required autofocus autocomplete="off">
                <button type="submit">Send</button>
            </form>
        </div>
    </div>

    <section class="panel">
        <h2>Last reply</h2>
        <p class="panel-note"><?= count(array_filter($_SESSION['history'], fn($m) => $m['role'] !== 'system')) ?> messages in the session, sent with <code>$agent->setHistory()</code>.</p>
        <?php example_timeline(isset($agent) ? $agent->getActivityEvents() : [], 'Send a message to see the model call it made.'); ?>
    </section>
</div>

<script>
    // Keep the newest message in view.
    var messages = document.getElementById('messages');
    messages.scrollTop = messages.scrollHeight;
</script>

<?php example_page_end(); ?>
