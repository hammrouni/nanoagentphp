<?php

/**
 * NanoAgent basic usage.
 *
 * Initialise an agent from NanoAgent/config.php, give it one custom tool, and
 * run a Task: a goal plus background context. The page shows the answer and,
 * from the activity log, every model call and tool call the run made.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Task;
use NanoAgent\Tools\FunctionTool;

// 1. Configuration: provider, model, API key (and base_url for OpenAI-compatible gateways).
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? '',
] + array_intersect_key($config, array_flip(['base_url', 'options']));

// 2. A custom tool: a PHP callable plus a JSON Schema the model reads to call it.
$secretTool = new FunctionTool(
    name: 'generate_secret_token',
    description: 'Generates a token from an input string.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'input' => ['type' => 'string', 'description' => 'The string to turn into a token'],
        ],
        'required' => ['input'],
    ],
    callable: fn(array $args) => 'TOKEN_' . strtoupper(strrev($args['input'])) . '_SECURE'
);

// 3. The agent.
$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: 'You are a helpful PHP technical assistant.',
    tools: [$secretTool]
);
$agent->enableActivityLogging();

$goal = trim((string) ($_POST['goal'] ?? "Generate a secret token for 'NanoAgent' and explain how it was created."));
$project = trim((string) ($_POST['project'] ?? 'NanoAgent Library'));
$response = null;
$error = null;

// 4. Run a Task on submit: the goal plus labelled background context.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $goal !== '') {
    try {
        $task = new Task($agent);
        if ($project !== '') {
            $task->addContext('Project', $project);
        }
        $response = $task->execute($goal);
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

example_page_start(
    'Basic task',
    'An agent with one custom tool runs a goal with background context. The model decides when to call the tool; the timeline shows each step.',
    $agent
);
?>

<div class="grid-split">
    <div class="stack">
        <form method="post" class="panel panel-request">
            <h2>Your request</h2>
            <label class="field">
                <span>Goal</span>
                <textarea name="goal" rows="3" required><?= e($goal) ?></textarea>
            </label>
            <div class="fields">
                <label class="field">
                    <span>Context: Project</span>
                    <input type="text" name="project" value="<?= e($project) ?>">
                    <small>Added with <code>$task->addContext('Project', …)</code></small>
                </label>
            </div>
            <div class="form-actions">
                <button type="submit">Run task</button>
            </div>
        </form>

        <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if ($response !== null): ?>
                <?= example_markdown($response) ?>
            <?php else: ?>
                <p class="answer-empty">Run the task. Ask for a token and the model will call <code>generate_secret_token</code> before answering.</p>
            <?php endif; ?>
        </section>
    </div>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline($agent->getActivityEvents()); ?>
    </section>
</div>

<?php example_page_end(); ?>
