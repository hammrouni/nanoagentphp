<?php

/**
 * NanoAgent API Integration Example
 * 
 * Demonstrates an agent fetching real-time data from an external public API
 * using the library's internal HttpClient utility within a FunctionTool.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;


// --- 1. Define a Real API Tool ---

/**
 * Weather Tool using wttr.in (a real, public weather service).
 */
$weatherApiTool = new FunctionTool(
    name: 'fetch_live_weather',
    description: 'Retrieves current weather status for any city worldwide using a real meteorological API.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'city' => ['type' => 'string', 'description' => 'The name of the city']
        ],
        'required' => ['city']
    ],
    callable: function(array $args) {
        $city = urlencode($args['city']);
        
        // Using wttr.in JSON format
        $url = "https://wttr.in/{$city}?format=j1";
        
        try {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10); // Increased timeout
            curl_setopt($ch, CURLOPT_USERAGENT, 'NanoAgent/1.0'); // Some APIs require a UA
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Fix for local dev environments
            
            $response = curl_exec($ch);
            
            if (curl_errno($ch)) {
                $error = curl_error($ch);
                curl_close($ch);
                return "Network error while reaching weather API: " . $error;
            }
            curl_close($ch);

            if (!$response) {
                return "Empty response from weather API.";
            }

            $data = json_decode($response, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return "Invalid JSON received from weather API: " . substr($response, 0, 100);
            }

            if (!isset($data['current_condition'][0])) {
                return "Could not find weather data for '{$args['city']}'. API might be rate limited or city not found.";
            }

            $current = $data['current_condition'][0];
            $temp = $current['temp_C'];
            $desc = $current['weatherDesc'][0]['value'];
            
            return "Current weather in {$args['city']}: {$desc}, Temperature: {$temp}°C.";

        } catch (Exception $e) {
            return "Error calling external API: " . $e->getMessage();
        }
    }
);

// --- 2. Setup Agent & Request ---

$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a meteorological assistant. You can retrieve real-time weather information for any city.",
    tools: [$weatherApiTool]
);
$agent->enableActivityLogging();

// The form uses GET, so a lookup is a shareable link (?city=Tokyo).
$submitted = isset($_GET['city']);
$city = trim((string) ($_GET['city'] ?? 'London'));
$question = "What is the real-time weather in $city right now?";
$response = null;
$error = null;

if ($submitted && $city !== '') {
    try {
        $response = $agent->chat($question);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

require_once __DIR__ . '/components/layout.php';

example_page_start(
    'API integration',
    'A weather assistant whose tool calls the public wttr.in API with curl. The answer is built from live data, not from the model\'s memory.',
    $agent
);
?>

<div class="grid-split">
    <div class="stack">
        <form method="get" class="panel panel-request">
            <h2>Live weather lookup</h2>
            <p class="panel-note">The agent is asked: “What is the real-time weather in <em>city</em> right now?”</p>
            <div class="input-group">
                <input type="text" name="city" value="<?= e($city) ?>" aria-label="City" placeholder="For example New York or Tokyo" required>
                <button type="submit">Get weather</button>
            </div>
        </form>

        <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if ($response !== null): ?>
                <?= example_markdown($response) ?>
            <?php else: ?>
                <p class="answer-empty">Enter a city. The model calls <code>fetch_live_weather</code>, which requests <code>https://wttr.in/&lt;city&gt;?format=j1</code>.</p>
            <?php endif; ?>
        </section>
    </div>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline($agent->getActivityEvents()); ?>
    </section>
</div>

<?php example_page_end(); ?>
