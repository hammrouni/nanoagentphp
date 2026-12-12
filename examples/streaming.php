<?php

/**
 * NanoAgent streaming.
 *
 * The page opens an EventSource to ?stream=1; that request runs
 * Agent::stream() and forwards each token as a Server-Sent Event, so the
 * answer appears as the model writes it.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;

// Load configuration (used by both the stream endpoint and the page header).
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? '',
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

// --- 1. The streaming endpoint (SSE) ---
if (isset($_GET['stream']) && !empty($_GET['message'])) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no'); // Disable buffering for Nginx

    $userMessage = trim((string) $_GET['message']);

    try {
        $agent = new Agent(
            llm: $llmConfig,
            systemPrompt: 'You are a helpful and concise streaming assistant.'
        );

        // Execute streaming: each token goes to the browser as one SSE message.
        $agent->stream($userMessage, function ($token) {
            echo 'data: ' . json_encode(['token' => $token]) . "\n\n";
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
        });

        // Signal completion
        echo "data: [DONE]\n\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    } catch (Throwable $e) {
        echo 'data: ' . json_encode(['error' => $e->getMessage()]) . "\n\n";
    }
    exit;
}

// --- 2. The page ---
example_page_start(
    'Streaming chat',
    'Tokens arrive as Server-Sent Events while the model writes. The browser shows each one as it lands.',
    $llmConfig
);
?>

<div class="grid-split">
    <div class="chat-container">
        <div class="chat-header">
            <h2>Live answer</h2>
            <span id="status" class="status-badge skipped" role="status">Ready</span>
        </div>

        <div class="chat-messages" id="chat">
            <div id="response" class="answer answer-empty">Ask something below. The answer streams in here.</div>
            <div id="indicator" class="typing-indicator" hidden>Waiting for the first token</div>
        </div>

        <div class="chat-input">
            <form id="streamForm" class="input-group">
                <input type="text" id="userInput" placeholder="Ask something" aria-label="Message" autofocus autocomplete="off" required>
                <button type="submit" id="sendBtn">Send</button>
            </form>
        </div>
    </div>

    <section class="panel">
        <h2>This stream</h2>
        <p class="panel-note">Measured in the browser from the events of <code>$agent->stream()</code>.</p>
        <table>
            <tbody>
                <tr><th scope="row">First token after</th><td class="num" id="statFirst">-</td></tr>
                <tr><th scope="row">Token events</th><td class="num" id="statChunks">-</td></tr>
                <tr><th scope="row">Characters</th><td class="num" id="statChars">-</td></tr>
                <tr><th scope="row">Total time</th><td class="num" id="statTotal">-</td></tr>
            </tbody>
        </table>
    </section>
</div>

<script>
    (function () {
        var form = document.getElementById('streamForm');
        var input = document.getElementById('userInput');
        var responseDiv = document.getElementById('response');
        var indicator = document.getElementById('indicator');
        var status = document.getElementById('status');
        var sendBtn = document.getElementById('sendBtn');
        var chat = document.getElementById('chat');
        var stat = {
            first: document.getElementById('statFirst'),
            chunks: document.getElementById('statChunks'),
            chars: document.getElementById('statChars'),
            total: document.getElementById('statTotal')
        };

        function setStatus(text, kind) {
            status.textContent = text;
            status.className = 'status-badge ' + kind;
        }

        function finish() {
            indicator.hidden = true;
            input.disabled = false;
            sendBtn.disabled = false;
            input.focus();
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var message = input.value.trim();
            if (!message) { return; }

            responseDiv.textContent = '';
            responseDiv.classList.remove('answer-empty');
            indicator.hidden = false;
            setStatus('Streaming', 'warning');
            input.value = '';
            input.disabled = true;
            sendBtn.disabled = true;

            var started = performance.now();
            var chunks = 0;
            var chars = 0;
            stat.first.textContent = '-';
            stat.chunks.textContent = '0';
            stat.chars.textContent = '0';
            stat.total.textContent = '-';

            var eventSource = new EventSource('streaming.php?stream=1&message=' + encodeURIComponent(message));

            eventSource.onmessage = function (event) {
                if (event.data === '[DONE]') {
                    eventSource.close();
                    stat.total.textContent = Math.round(performance.now() - started) + ' ms';
                    setStatus('Done', 'success');
                    finish();
                    return;
                }

                var data;
                try {
                    data = JSON.parse(event.data);
                } catch (e) {
                    console.error('Failed to parse SSE data', e);
                    return;
                }
                if (data.token) {
                    if (chunks === 0) {
                        indicator.hidden = true;
                        stat.first.textContent = Math.round(performance.now() - started) + ' ms';
                    }
                    chunks++;
                    chars += data.token.length;
                    responseDiv.textContent += data.token;
                    stat.chunks.textContent = chunks;
                    stat.chars.textContent = chars;
                    chat.scrollTop = chat.scrollHeight;
                }
                if (data.error) {
                    eventSource.close();
                    responseDiv.textContent = 'The stream stopped: ' + data.error;
                    setStatus('Error', 'error');
                    finish();
                }
            };

            eventSource.onerror = function (err) {
                console.error('EventSource failed:', err);
                eventSource.close();
                setStatus('Connection failed', 'error');
                finish();
            };
        });
    })();
</script>

<?php example_page_end(); ?>
