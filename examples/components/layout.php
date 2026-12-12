<?php
/**
 * Shared page chrome for the examples.
 *
 *   require_once __DIR__ . '/components/layout.php';
 *
 *   example_page_start('Basic task', 'One-line description of what the page does.', $agent);
 *   ... panels ...
 *   example_timeline($agent->getActivityEvents());
 *   example_page_end();
 *
 * Keeps every page on the same head (fonts, stylesheet, theme before first
 * paint), header (back link, title, provider line, theme toggle) and run
 * timeline, so each example file is about NanoAgent, not about HTML.
 */

declare(strict_types=1);

if (!function_exists('e')) {
    /** HTML-escape any scalar for output. */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/**
 * Open the document: <head>, header and the page container.
 *
 * @param \NanoAgent\Agent|array<string, mixed>|null $llm The agent (or its llm config)
 *        whose provider, model and endpoint are shown under the title.
 */
function example_page_start(string $title, string $description, $llm = null, string $backHref = 'index.php'): void
{
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title === 'NanoAgent examples' ? $title : $title . ' - NanoAgent examples') ?></title>
    <script>
        // Set the theme before first paint: saved choice, else the OS preference.
        (function () {
            try {
                var saved = localStorage.getItem('nanoagent-theme');
                if (saved === 'light' || saved === 'dark') {
                    document.documentElement.setAttribute('data-theme', saved);
                }
            } catch (e) {}
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600&display=swap">
    <link rel="stylesheet" href="style.css">
    <link rel="icon" href="../site/assets/favicon.ico">
</head>
<body>
<div class="container">
    <header class="header">
        <?php if ($backHref !== ''): ?>
            <a href="<?= e($backHref) ?>" class="nav-back">All examples</a>
        <?php endif; ?>
        <h1><?= e($title) ?></h1>
        <?php if ($description !== ''): ?>
            <p><?= e($description) ?></p>
        <?php endif; ?>
        <?php if ($llm !== null) { example_config_line($llm); } ?>
        <button type="button" class="theme-toggle" data-theme-toggle aria-pressed="false">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <circle cx="12" cy="12" r="8.5"/>
                <path d="M12 3.5a8.5 8.5 0 0 0 0 17z" fill="currentColor"/>
            </svg>
            <span data-theme-label>Dark theme</span>
        </button>
    </header>
<?php
}

/** Close the page container and wire the theme toggle. */
function example_page_end(): void
{
    ?>
</div>
<script>
    (function () {
        var root = document.documentElement;
        var button = document.querySelector('[data-theme-toggle]');
        if (!button) { return; }
        var label = button.querySelector('[data-theme-label]');
        var media = window.matchMedia('(prefers-color-scheme: dark)');

        function current() {
            return root.getAttribute('data-theme') || (media.matches ? 'dark' : 'light');
        }
        function render() {
            var dark = current() === 'dark';
            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
            label.textContent = dark ? 'Light theme' : 'Dark theme';
            button.title = dark ? 'Switch to the light theme' : 'Switch to the dark theme';
        }
        button.addEventListener('click', function () {
            var next = current() === 'dark' ? 'light' : 'dark';
            root.setAttribute('data-theme', next);
            try { localStorage.setItem('nanoagent-theme', next); } catch (e) {}
            render();
        });
        if (media.addEventListener) { media.addEventListener('change', render); }
        render();
    })();
</script>
</body>
</html>
<?php
}

/**
 * Provider, model and endpoint as one quiet line.
 *
 * @param \NanoAgent\Agent|array<string, mixed> $llm
 */
function example_config_line($llm): void
{
    $config = $llm instanceof \NanoAgent\Agent ? $llm->getLlmConfig() : (array) $llm;
    $model = (string) ($config['model'] ?? '');
    $provider = (string) ($config['provider'] ?? '');

    // An explicit provider wins and the model is shown whole ("palimpsest/supermode"
    // is one model id). Only without a provider is "provider/model" split.
    if ($provider === '' && str_contains($model, '/')) {
        [$provider, $model] = explode('/', $model, 2);
    }

    $items = [
        'Provider' => $provider !== '' ? example_provider_name($provider) : 'Not set',
        'Model' => $model !== '' ? $model : 'Not set',
    ];
    if (!empty($config['base_url'])) {
        $items['Endpoint'] = (string) $config['base_url'];
    }
    ?>
    <dl class="config-line">
        <?php foreach ($items as $label => $value): ?>
            <div><dt><?= e($label) ?></dt><dd><?= e($value) ?></dd></div>
        <?php endforeach; ?>
    </dl>
<?php
}

/** Display name for a provider key from the config. */
function example_provider_name(string $provider): string
{
    $names = [
        'openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'groq' => 'Groq',
        'gemini' => 'Gemini', 'google' => 'Google', 'mistral' => 'Mistral',
        'ollama' => 'Ollama', 'openrouter' => 'OpenRouter', 'deepseek' => 'DeepSeek',
        'xai' => 'xAI', 'together' => 'Together',
    ];
    return $names[strtolower($provider)] ?? ucfirst($provider);
}

/**
 * Render a model answer: a small, safe Markdown subset.
 *
 * Text is HTML-escaped first, then headings, lists, fenced code, bold,
 * italics, inline code and paragraphs are formatted. No raw HTML or links
 * from the model reach the page.
 */
function example_markdown(string $text): string
{
    $inline = static function (string $s): string {
        $s = e($s);
        $codes = [];
        $s = preg_replace_callback('/`([^`]+)`/', static function ($m) use (&$codes) {
            $codes[] = '<code>' . $m[1] . '</code>';
            return "\x00" . (count($codes) - 1) . "\x00";
        }, $s) ?? $s;
        $s = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $s) ?? $s;
        $s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $s) ?? $s;
        return preg_replace_callback("/\x00(\d+)\x00/", static fn($m) => $codes[(int) $m[1]], $s) ?? $s;
    };

    $lines = preg_split('/\R/', trim($text)) ?: [];
    $html = '';
    $para = [];
    $list = null;      // 'ul' | 'ol' | null
    $inCode = false;
    $code = [];

    $flushPara = static function () use (&$para, &$html, $inline) {
        if ($para !== []) {
            $html .= '<p>' . implode('<br>', array_map($inline, $para)) . '</p>';
            $para = [];
        }
    };
    $closeList = static function () use (&$list, &$html) {
        if ($list !== null) {
            $html .= "</$list>";
            $list = null;
        }
    };

    foreach ($lines as $line) {
        if (preg_match('/^\s*```/', $line)) {
            if ($inCode) {
                $html .= '<pre class="code">' . e(implode("\n", $code)) . '</pre>';
                $code = [];
                $inCode = false;
            } else {
                $flushPara();
                $closeList();
                $inCode = true;
            }
            continue;
        }
        if ($inCode) {
            $code[] = $line;
            continue;
        }
        if (trim($line) === '') {
            $flushPara();
            $closeList();
            continue;
        }
        if (preg_match('/^\s*#{1,6}\s+(.*)$/', $line, $m)) {
            $flushPara();
            $closeList();
            $html .= '<h3>' . $inline(rtrim($m[1], " #")) . '</h3>';
            continue;
        }
        if (preg_match('/^\s*([-*+]|\d+[.)])\s+(.*)$/', $line, $m)) {
            $flushPara();
            $type = ctype_digit(rtrim($m[1], '.)')) ? 'ol' : 'ul';
            if ($list !== $type) {
                $closeList();
                $html .= "<$type>";
                $list = $type;
            }
            $html .= '<li>' . $inline($m[2]) . '</li>';
            continue;
        }
        if (preg_match('/^\s*(-{3,}|\*{3,})\s*$/', $line)) {
            $flushPara();
            $closeList();
            continue;
        }
        $closeList();
        $para[] = $line;
    }
    if ($inCode) {
        $html .= '<pre class="code">' . e(implode("\n", $code)) . '</pre>';
    }
    $flushPara();
    $closeList();

    return '<div class="answer prose">' . $html . '</div>';
}

/** The error panel: what went wrong, in the library's own words. */
function example_error(?string $message, string $hint = ''): void
{
    if ($message === null || $message === '') {
        return;
    }
    ?>
    <div class="error-box" role="alert">
        <strong>The run stopped.</strong> <?= e($message) ?>
        <?php if ($hint !== ''): ?><br><span class="muted"><?= e($hint) ?></span><?php endif; ?>
    </div>
<?php
}

/**
 * Render what the agent did, step by step, from Agent::getActivityEvents().
 *
 * Model calls are merged with their usage; each tool call is shown with its
 * arguments and the result fed back to the model. Results with a guardrail or
 * policy code (tool_denied, invalid_arguments) and tool errors are marked blocked.
 *
 * @param array<int, array{event: string, data: mixed, timestamp?: float}> $events
 */
function example_timeline(array $events, string $emptyText = 'Run the example to see each step here.'): void
{
    $steps = example_timeline_steps($events);
    if ($steps === []) {
        echo '<p class="timeline-empty">' . e($emptyText) . '</p>';
        return;
    }
    echo '<ol class="timeline">';
    foreach ($steps as $step) {
        echo '<li class="timeline-step ' . e($step['class']) . '">';
        echo '<div class="timeline-head"><span class="timeline-title">' . $step['title'] . '</span>';
        if ($step['meta'] !== '') {
            echo '<span class="timeline-meta">' . e($step['meta']) . '</span>';
        }
        echo '</div>';
        if ($step['body'] !== '' || $step['pre'] !== []) {
            echo '<div class="timeline-body">';
            if ($step['body'] !== '') {
                echo e($step['body']);
            }
            foreach ($step['pre'] as $pre) {
                echo '<pre>' . e($pre) . '</pre>';
            }
            echo '</div>';
        }
        echo '</li>';
    }
    echo '</ol>';
}

/**
 * @param array<int, array{event: string, data: mixed, timestamp?: float}> $events
 * @return list<array{class: string, title: string, meta: string, body: string, pre: list<string>}>
 */
function example_timeline_steps(array $events): array
{
    $steps = [];
    $call = 0;
    $openModel = null;   // index of the model-call step awaiting its usage
    $openTool = [];      // tool name => index of the step awaiting its result
    $startedAt = null;

    $json = static fn($v): string => is_string($v)
        ? $v
        : (string) json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $clip = static fn(string $s, int $max = 600): string => mb_strlen($s) > $max ? mb_substr($s, 0, $max) . ' …' : $s;

    foreach ($events as $event) {
        $name = $event['event'] ?? '';
        $data = $event['data'] ?? null;
        $time = isset($event['timestamp']) ? (float) $event['timestamp'] : null;

        switch ($name) {
            case 'message.user':
                $steps[] = ['class' => '', 'title' => 'You asked', 'meta' => '', 'body' => $clip((string) $data, 400), 'pre' => []];
                break;

            case 'memory.load':
                if (is_array($data) && ($data['messages'] ?? 0) > 0) {
                    $steps[] = ['class' => '', 'title' => 'Loaded memory', 'meta' => '',
                        'body' => sprintf('%d earlier messages from session %s.', $data['messages'], $data['session_id'] ?? ''), 'pre' => []];
                }
                break;

            case 'request.start':
            case 'request.start_stream':
                $call++;
                $startedAt = $time;
                $steps[] = ['class' => '', 'title' => 'Model call ' . $call, 'meta' => $name === 'request.start_stream' ? 'streaming' : '', 'body' => '', 'pre' => []];
                $openModel = array_key_last($steps);
                break;

            case 'request.end':
            case 'request.end_stream':
                if ($openModel === null) {
                    break;
                }
                $toolCalls = is_array($data) ? ($data['tool_calls'] ?? []) : [];
                if (is_array($toolCalls) && $toolCalls !== []) {
                    $names = array_map(static fn($c) => '<code>' . e($c['function']['name'] ?? '?') . '</code>', $toolCalls);
                    $steps[$openModel]['title'] = 'Model call ' . $call . ' asked for ' . implode(', ', $names);
                } else {
                    $steps[$openModel]['title'] = 'Model call ' . $call . ' answered';
                    $steps[$openModel]['class'] = 'is-answer';
                }
                if (is_array($data) && !empty($data['cached'])) {
                    $steps[$openModel]['body'] = 'Served from the response cache, no tokens spent.';
                }
                if ($startedAt !== null && $time !== null) {
                    $steps[$openModel]['meta'] = trim($steps[$openModel]['meta'] . ' ' . number_format(($time - $startedAt) * 1000) . ' ms');
                }
                break;

            case 'usage':
                if ($openModel !== null && $data instanceof \NanoAgent\Usage\UsageEntry) {
                    $usage = sprintf('%s in, %s out tokens', number_format($data->promptTokens), number_format($data->completionTokens));
                    if ($data->estimatedCost > 0) {
                        $usage .= sprintf(', $%.6f', $data->estimatedCost);
                    }
                    $steps[$openModel]['meta'] = trim($steps[$openModel]['meta'] . ', ' . $usage, ', ');
                    $openModel = null;
                }
                break;

            case 'tool.execute':
                $tool = (string) ($data['name'] ?? '?');
                $steps[] = ['class' => 'is-tool', 'title' => 'Ran <code>' . e($tool) . '</code>', 'meta' => '',
                    'body' => '', 'pre' => ['Arguments: ' . $clip($json($data['args'] ?? []))]];
                $openTool[$tool] = array_key_last($steps);
                break;

            case 'tool.result':
                $tool = (string) ($data['name'] ?? '?');
                $output = $json($data['output'] ?? '');
                $blocked = example_result_blocked($output);
                if (isset($openTool[$tool])) {
                    $i = $openTool[$tool];
                    unset($openTool[$tool]);
                } else {
                    // A result without a run step: a policy or guard refused the call before it ran.
                    $steps[] = ['class' => 'is-tool', 'title' => '<code>' . e($tool) . '</code>', 'meta' => '', 'body' => '', 'pre' => []];
                    $i = array_key_last($steps);
                }
                if ($blocked !== null) {
                    $steps[$i]['class'] = 'is-blocked';
                    $steps[$i]['title'] = 'Blocked <code>' . e($tool) . '</code>';
                    $steps[$i]['meta'] = $blocked;
                    // Guard and policy refusals carry a readable message; show that, not the JSON.
                    $decoded = json_decode($output, true);
                    if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
                        $steps[$i]['body'] = $decoded['message'] . (isset($decoded['field']) ? ' (field: ' . $decoded['field'] . ')' : '');
                        break;
                    }
                }
                $steps[$i]['pre'][] = 'Result: ' . $clip($output);
                break;

            case 'memory.save':
                if (is_array($data)) {
                    $steps[] = ['class' => '', 'title' => 'Saved memory', 'meta' => '',
                        'body' => sprintf('%d messages in session %s.', $data['messages'] ?? 0, $data['session_id'] ?? ''), 'pre' => []];
                }
                break;
        }
    }

    return $steps;
}

/** The reason a tool result counts as blocked, or null when the tool ran normally. */
function example_result_blocked(string $output): ?string
{
    $decoded = json_decode($output, true);
    if (is_array($decoded) && isset($decoded['code']) && is_string($decoded['code']) && $decoded['code'] !== 'ok') {
        return str_replace('_', ' ', $decoded['code']);
    }
    if (str_starts_with($output, 'Error') || str_starts_with($output, 'Tool not found')) {
        return 'tool error';
    }
    return null;
}
