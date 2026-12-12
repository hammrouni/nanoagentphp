<?php

/**
 * NanoAgent Structured Output Example
 * 
 * Demonstrates how to use Tools to extract strictly structured data (JSON) 
 * from unstructured natural language text. This common pattern is useful 
 * for data processing, form automation, and information extraction.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;

// --- 1. Define the Data Schema via a Tool ---
$extractedData = null;

/**
 * We define a tool that represents the "schema" of the data we want to extract.
 * By instructing the AI to "call this tool to save results", we effectively
 * force it to produce output that matches our JSON schema.
 */
$extractionTool = new FunctionTool(
    name: 'save_profile',
    description: 'Saves the extracted user profile data into the system.',
    parameters: [
        'type' => 'object', 
        'properties' => [
            'full_name' => ['type' => 'string', 'description' => 'The person\'s full name'],
            'job_title' => ['type' => 'string', 'description' => 'Current or most recent job title'],
            'skills' => [
                'type' => 'array', 
                'items' => ['type' => 'string'],
                'description' => 'List of technical skills mentioned (e.g. PHP, Docker)'
            ],
            'experience_years' => ['type' => 'integer', 'description' => 'Total years of industry experience'],
            'is_open_to_work' => ['type' => 'boolean', 'description' => 'Whether the person is explicitly looking for new opportunities']
        ], 
        'required' => ['full_name', 'skills']
    ],
    // The callable captures the AI-generated arguments into a local variable for display.
    callable: function(array $args) use (&$extractedData) {
        $extractedData = $args;
        return "Internal: Profile for {$args['full_name']} captured for display.";
    }
);

// --- 2. Setup Agent & Input ---
$inputText = "Hi, I'm Sarah Jenkins. I've been a Senior PHP Developer for about 8 years now. I love working with Laravel, Symfony, and Docker. Currently, I'm leading a team of 4. I'm not actively looking, but open to interesting offers.";

// Support custom input via the web form.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['bio'])) {
    $inputText = trim((string) $_POST['bio']);
}

$agentResponse = null;
$error = null;

// Load configuration.
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config     = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? '',
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

// 1. Instantiate the Agent with strict extraction instructions.
$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a precise data extraction specialist. Your ONLY task is to identify profile details from the text and call the `save_profile` tool once. Answer only via tool call.",
    tools: [$extractionTool]
);
$agent->enableActivityLogging();

// 2. Process the text on submit.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $agentResponse = $agent->chat($inputText);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

/** Show a typed value the way it came out of the tool call. */
$typed = static function ($value): array {
    if (is_bool($value)) {
        return [$value ? 'true' : 'false', 'boolean'];
    }
    if (is_int($value) || is_float($value)) {
        return [(string) $value, 'number'];
    }
    if (is_array($value)) {
        return [implode(', ', array_map('strval', $value)), 'array of ' . count($value)];
    }
    return [(string) $value, 'string'];
};

$schemaFields = $extractionTool->toArray()['function']['parameters']['properties'] ?? [];
$required = $extractionTool->toArray()['function']['parameters']['required'] ?? [];

example_page_start(
    'Structured output',
    'The model reads free text and fills in a tool schema. The tool arguments are your typed data, checked against the JSON Schema you wrote.',
    $agent
);
?>

<div class="grid-split-inv">
    <form method="post" class="panel panel-request">
        <h2>Text to read</h2>
        <label class="field">
            <span>Profile text</span>
            <textarea name="bio" rows="9" required><?= e($inputText) ?></textarea>
            <small>Any bio, email or CV fragment. Missing details stay empty.</small>
        </label>
        <div class="form-actions">
            <button type="submit">Extract profile</button>
        </div>
    </form>

    <div class="stack">
        <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Extracted profile</h2>
            <?php if ($extractedData !== null): ?>
                <div class="stack">
                <div class="table-scroll">
                    <table>
                        <thead><tr><th>Field</th><th>Value</th><th>Type</th></tr></thead>
                        <tbody>
                            <?php foreach ($schemaFields as $field => $spec): ?>
                                <tr>
                                    <td><code><?= e($field) ?></code><?= in_array($field, $required, true) ? ' <span class="muted small">required</span>' : '' ?></td>
                                    <?php if (array_key_exists($field, $extractedData)): ?>
                                        <?php [$shown, $kind] = $typed($extractedData[$field]); ?>
                                        <td><?= e($shown) ?></td>
                                        <td class="muted"><?= e($kind) ?></td>
                                    <?php else: ?>
                                        <td class="muted">Not in the text</td>
                                        <td class="muted">-</td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small muted">Tool arguments as received</p>
                <pre class="json-box"><?= e(json_encode($extractedData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                </div>
            <?php elseif ($agentResponse !== null): ?>
                <div class="notice">The model answered without calling <code>save_profile</code>, so nothing was extracted. Its reply:</div>
                <?= example_markdown($agentResponse) ?>
            <?php else: ?>
                <p class="answer-empty">Run the extraction. The model calls <code>save_profile</code> once with the fields it found.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($agent->getActivityEvents()); ?>
        </section>
    </div>
</div>

<?php example_page_end(); ?>
