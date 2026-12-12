<?php

/**
 * NanoAgent Multi-Tool Workflow Example
 * 
 * Demonstrates an agent orchestrating multiple specialized tools 
 * in a single logical chain to solve a complex, multi-step user request.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;

// --- 1. Define Specialized Tools ---

$locationTool = new FunctionTool(
    name: 'detect_user_location',
    description: 'Determines the users current city and country based on their IP or system context.',
    parameters: ['type' => 'object', 'properties' => new stdClass()],
    callable: fn() => ['city' => 'Paris', 'country' => 'France']
);

$weatherTool = new FunctionTool(
    name: 'get_current_weather',
    description: 'Fetches the live weather forecast for a given city.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'city' => ['type' => 'string', 'description' => 'The city name']
        ],
        'required' => ['city']
    ],
    callable: function(array $args) {
        $observations = [
            'Paris' => 'Cloudy, 14°C',
            'London' => 'Rainy, 11°C',
            'New York' => 'Sunny, 22°C'
        ];
        return $observations[$args['city']] ?? 'Weather data unavailable for this location.';
    }
);

$eventTool = new FunctionTool(
    name: 'search_local_events',
    description: 'Searches for upcoming cultural events or concerts in a specific city.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'city' => ['type' => 'string', 'description' => 'The city name']
        ],
        'required' => ['city']
    ],
    callable: function(array $args) {
        if ($args['city'] === 'Paris') {
            return [
                ['name' => 'Jazz Festival at Le Caveau', 'time' => '20:00'],
                ['name' => 'Art Exhibition: Monet at Grand Palais', 'time' => '10:00-18:00']
            ];
        }
        return "No specific events found for {$args['city']} today.";
    }
);

// --- 2. Initialize Agent with the Tool Suite ---

$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a highly efficient personal concierge. You have access to location, weather, and event tools. When answering, first describe the location and weather, then list any relevant events.",
    tools: [$locationTool, $weatherTool, $eventTool]
);
$agent->enableActivityLogging();

// ?q= still works as a shareable link; the form posts.
$submitted = $_POST['q'] ?? $_GET['q'] ?? null;
$userRequest = trim((string) ($submitted ?? "Check where I am, get the weather there, and see if there are any jazz events tonight."));
$finalResponse = null;
$error = null;

// --- 3. Execute the Workflow: the model chains location, weather and events itself ---
if ($submitted !== null && $userRequest !== '') {
    try {
        $finalResponse = $agent->chat($userRequest);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

require_once __DIR__ . '/components/layout.php';

example_page_start(
    'Multi-tool workflow',
    'A concierge with three tools: location, weather and local events. One request needs all three, and the model decides the order.',
    $agent
);
?>

<form method="post" class="panel panel-request">
    <h2>Your request</h2>
    <p class="panel-note">The tools know Paris, London and New York. Events exist only for Paris.</p>
    <div class="input-group">
        <input type="text" name="q" value="<?= e($userRequest) ?>" aria-label="Request" placeholder="Ask something, e.g. check the weather in London" required>
        <button type="submit">Run workflow</button>
    </div>
</form>

<?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

<div class="grid-split">
    <section class="panel">
        <h2>Concierge answer</h2>
        <?php if ($finalResponse !== null): ?>
            <?= example_markdown($finalResponse) ?>
        <?php else: ?>
            <p class="answer-empty">Run the workflow. Expect <code>detect_user_location</code> first, then weather and events for that city.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline($agent->getActivityEvents()); ?>
    </section>
</div>

<?php example_page_end(); ?>
