<?php

/**
 * NanoAgent SSE Framing Example
 * 
 * Demonstrates Agent::streamSSE(), which yields typed StreamEvent objects
 * (token, tool, done) that this endpoint forwards one per Server-Sent Event,
 * and a browser consumer that dispatches on the JSON `type`.
 * 
 * Full contract: docs/sse-framing.md
 * 
 * ## Event Schema for JS/SSE Consumers
 * 
 * Each SSE frame is `event: <type>` + `data: <json>`. The JSON object always
 * has a `type`; the other fields depend on it and are never omitted (nullable
 * fields are null).
 * 
 * 1. Text delta:     `{"type":"token","content":"..."}`
 * 2. Tool call, before it runs and after it returns (same id):
 *    `{"type":"tool","phase":"start","id":"call_1","name":"calculator","index":0,"arguments":"{\"a\":10}","result":null}`
 *    `{"type":"tool","phase":"end","id":"call_1","name":"calculator","index":0,"arguments":"{\"a\":10}","result":"15"}`
 * 3. Terminal event: `{"type":"done","content":"...","tool_calls":1}`
 * 
 * streamSSE() itself emits only those three types. Errors (provider failure,
 * iteration cap) are thrown; this endpoint turns them into one `event: error`
 * frame of its own, which is app-level, not part of the library schema.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;

// --- 1. Handle the SSE Streaming Endpoint ---
if (isset($_GET['stream_sse']) && !empty($_GET['message'])) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');

    $userMessage = trim($_GET['message']);

    try {
        $configFile = __DIR__ . '/../NanoAgent/config.php';
        $config = file_exists($configFile) ? require $configFile : [];

        $llmConfig = [
            'provider' => $config['provider'] ?? 'groq',
            'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
            'api_key'  => $config['api_key']  ?? ''
        ] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

        // Register a calculator tool to demonstrate tool events
        $calculator = new FunctionTool(
            name: 'calculator',
            description: 'Add two numbers',
            parameters: [
                'type' => 'object',
                'properties' => [
                    'a' => ['type' => 'number', 'description' => 'First number'],
                    'b' => ['type' => 'number', 'description' => 'Second number'],
                ],
                'required' => ['a', 'b'],
            ],
            callable: fn(array $args) => $args['a'] + $args['b'],
        );

        $agent = new Agent(
            llm: $llmConfig,
            systemPrompt: "You are a helpful assistant with calculator access.",
            tools: [$calculator]
        );

        // Stream typed events from streamSSE() generator: one SSE frame per
        // event, with the SSE `event:` field set to the JSON `type` so both
        // EventSource users (addEventListener('token', ...)) and fetch users
        // (JSON.parse(event.data).type) can dispatch on it.
        foreach ($agent->streamSSE($userMessage) as $event) {
            echo "event: {$event->type}\ndata: {$event->toJson()}\n\n";
            if (function_exists('ob_flush') && ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }

    } catch (Throwable $e) {
        // streamSSE() throws ProviderException/AgentException; the error frame
        // is this endpoint's own convention, not a library event type.
        echo "event: error\ndata: " . json_encode(['type' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }
    exit;
}

// --- 2. The browser consumer ---
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$pageLlm = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
] + array_intersect_key($config, array_flip(['base_url']));

example_page_start(
    'SSE framing',
    'Agent::streamSSE() yields typed token, tool and done events. This page reads them with fetch() and dispatches on the JSON type, the way your JavaScript client would.',
    $pageLlm
);
?>

<style>
    /* Event labels in the log: text first, color second. */
    .event-log > div { padding: 0.15rem 0; border-bottom: 1px solid rgba(143, 163, 184, 0.14); }
    .event-token { color: #8fd0f5; }
    .event-tool-start { color: #ddb268; }
    .event-tool-end { color: #e6c88f; }
    .event-done { color: #62c493; font-weight: 600; }
    .event-error { color: #ec8170; font-weight: 600; }
</style>

<div class="grid-split-inv">
    <div class="stack">
        <section class="panel panel-request">
            <h2>Your request</h2>
            <p class="panel-note">The agent has a <code>calculator</code> tool, so an addition produces tool events between the tokens.</p>
            <div class="input-group">
                <input type="text" id="userInput" value="What is 123 + 456?" aria-label="Message" autofocus autocomplete="off">
                <button type="button" id="sendBtn" onclick="sendSSEStream()">Stream events</button>
            </div>
        </section>

        <section class="panel">
            <h2>Answer <span id="status" class="status-badge skipped" role="status">Ready</span></h2>
            <div id="outputContent" class="answer answer-empty">The text from token events, replaced by the done event's content at the end.</div>
        </section>
    </div>

    <section class="panel">
        <h2>Events as received</h2>
        <p class="panel-note">One line per SSE frame: <code>event: &lt;type&gt;</code> plus a JSON <code>data:</code> line. Contract in <code>docs/sse-framing.md</code>.</p>
        <div id="eventLog" class="log-box event-log">No events yet.</div>
    </section>
</div>

<script>
    function logEvent(className, text) {
        const log = document.getElementById('eventLog');
        log.innerHTML += `<div class="${className}">${text}</div>`;
        log.scrollTop = log.scrollHeight;
    }

    function setStatus(status, text, kind) {
        status.innerText = text;
        status.className = 'status-badge ' + kind;
    }

    async function sendSSEStream() {
        const input = document.getElementById('userInput');
        const log = document.getElementById('eventLog');
        const outputContent = document.getElementById('outputContent');
        const status = document.getElementById('status');
        const sendBtn = document.getElementById('sendBtn');
        const message = input.value.trim();

        if (!message) return;

        // UI reset
        log.innerHTML = '';
        outputContent.innerText = '';
        if (outputContent.classList) outputContent.classList.remove('answer-empty');
        setStatus(status, 'Connecting', 'warning');
        input.disabled = true;
        sendBtn.disabled = true;

        const url = `sse_framing.php?stream_sse=1&message=${encodeURIComponent(message)}`;

        try {
            const response = await fetch(url);
            if (!response.ok) throw new Error(`HTTP error, status ${response.status}`);

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            let fullText = '';
            const toolCalls = [];

            setStatus(status, 'Receiving events', 'warning');

            while (true) {
                const { value, done } = await reader.read();
                if (done) break;

                buffer += decoder.decode(value, { stream: true });
                // One SSE frame ends with a blank line; a read can split a
                // frame, so keep the tail until the next read.
                const parts = buffer.split('\n\n');
                buffer = parts.pop();

                for (const frame of parts) {
                    const data = frame.split('\n')
                        .filter((line) => line.startsWith('data: '))
                        .map((line) => line.slice(6))
                        .join('\n');
                    if (!data) continue;

                    let event;
                    try {
                        event = JSON.parse(data);
                    } catch (e) {
                        console.error('Failed to parse SSE JSON:', data, e);
                        continue;
                    }

                    switch (event.type) {
                        case 'token':
                            fullText += event.content;
                            outputContent.innerText = fullText;
                            logEvent('event-token', `[TOKEN] ${escapeHtml(event.content)}`);
                            break;
                        case 'tool':
                            if (event.phase === 'start') {
                                toolCalls.push({ id: event.id, name: event.name, args: event.arguments, result: null });
                                logEvent('event-tool-start', `[TOOL START] ${escapeHtml(event.name)}(${escapeHtml(event.arguments)}) id=${escapeHtml(event.id)} #${event.index}`);
                            } else {
                                const call = toolCalls.find((c) => c.id === event.id);
                                if (call) call.result = event.result;
                                logEvent('event-tool-end', `[TOOL END] ${escapeHtml(event.name)} -> ${escapeHtml(event.result)}`);
                            }
                            break;
                        case 'done':
                            if (event.content !== fullText) outputContent.innerText = event.content;
                            logEvent('event-done', `[DONE] ${event.content.length} chars, ${event.tool_calls} tool call(s)`);
                            setStatus(status, 'Completed', 'success');
                            break;
                        case 'error':
                            logEvent('event-error', `[ERROR] ${escapeHtml(event.message)}`);
                            setStatus(status, 'Error', 'error');
                            break;
                    }
                }
            }
        } catch (err) {
            logEvent('event-error', `[FETCH ERROR] ${escapeHtml(err.message)}`);
            setStatus(status, 'Connection failed', 'error');
        } finally {
            input.disabled = false;
            sendBtn.disabled = false;
            input.focus();
        }
    }

    function escapeHtml(str) {
        return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    document.getElementById('userInput').addEventListener('keypress', function (e) {
        if (e.key === 'Enter') sendSSEStream();
    });
</script>

<?php example_page_end(); ?>
