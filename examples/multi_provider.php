<?php

/**
 * NanoAgent multi-provider.
 *
 * The same request sent to several providers through the same Agent API:
 * only the 'llm' array changes. Providers without an API key are skipped.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;

// 1. Configuration: defaults from the central configuration file.
$configFile = __DIR__ . '/../NanoAgent/config.php';
$defaultConfig = file_exists($configFile) ? require $configFile : [];

$apiKey   = $defaultConfig['api_key']  ?? '';
$provider = $defaultConfig['provider'] ?? 'groq';
$model    = $defaultConfig['model']    ?? 'llama-3.3-70b-versatile';

$configuredLlm = ['provider' => $provider, 'model' => $model, 'api_key' => $apiKey ?: 'demo-key']
    + array_intersect_key($defaultConfig, array_flip(['base_url', 'options']));

/**
 * The provider configurations to compare. Targeting another platform is a
 * different 'llm' array; the Agent code stays the same.
 */
$configs = [
    'Mock' => [
        'llm' => ['provider' => 'mock', 'model' => 'test-model', 'api_key' => 'mock-key'],
        'description' => 'Local mock provider for offline development and tests.',
    ],
    'Configured (' . example_provider_name($provider) . ')' => [
        'llm' => $configuredLlm,
        'description' => 'Your default provider from NanoAgent/config.php.',
    ],
    'OpenAI' => [
        'llm' => ['provider' => 'openai', 'model' => 'gpt-4o', 'api_key' => getenv('OPENAI_API_KEY') ?: ''],
        'description' => 'Needs the OPENAI_API_KEY environment variable.',
    ],
];

$prompt = trim((string) ($_POST['prompt'] ?? 'Verify connection.'));
$results = [];

// 2. On submit, send the same prompt to each provider.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $prompt !== '') {
    foreach ($configs as $name => $config) {
        $result = [
            'name'     => $name,
            'desc'     => $config['description'],
            'model'    => $config['llm']['model'],
            'status'   => 'Pending',
            'response' => '',
            'cls'      => '',
            'ms'       => null,
            'tokens'   => null,
        ];

        // Skip non-mock providers without a usable API key.
        if ($name !== 'Mock' && (empty($config['llm']['api_key']) || $config['llm']['api_key'] === 'demo-key')) {
            $result['status']   = 'Skipped';
            $result['response'] = 'No API key for this provider, so it was not called.';
            $result['cls']      = 'skipped';
        } else {
            try {
                // A temporary agent per provider: same code, different 'llm'.
                $agent = new Agent(
                    llm: $config['llm'],
                    systemPrompt: "You are testing the $name provider. Reply with a short message identifying yourself."
                );
                $agent->enableActivityLogging();
                $started = microtime(true);
                $response = $agent->chat($prompt);

                $result['ms']       = (int) round((microtime(true) - $started) * 1000);
                $result['status']   = 'Answered';
                $result['response'] = $response;
                $result['cls']      = 'success';
                foreach ($agent->getActivityEvents() as $event) {
                    if ($event['event'] === 'usage' && $event['data'] instanceof \NanoAgent\Usage\UsageEntry) {
                        $result['tokens'] = ($result['tokens'] ?? 0) + $event['data']->totalTokens;
                    }
                }
            } catch (Throwable $e) {
                $result['status']   = 'Error';
                $result['response'] = $e->getMessage();
                $result['cls']      = 'error';
            }
        }
        $results[] = $result;
    }
}

example_page_start(
    'Multi-provider',
    'One prompt, several providers. Switching provider is a different llm array; the Agent code does not change.',
    $configuredLlm
);
?>

<form method="post" class="panel panel-request">
    <h2>Your request</h2>
    <div class="input-group">
        <input type="text" name="prompt" value="<?= e($prompt) ?>" aria-label="Prompt" required>
        <button type="submit">Send to all providers</button>
    </div>
    <p class="panel-note">Sent to <?= e(implode(', ', array_keys($configs))) ?>. Providers without an API key are skipped.</p>
</form>

<?php if ($results === []): ?>
    <div class="card-grid">
        <?php foreach ($configs as $name => $config): ?>
            <section class="panel">
                <h2><?= e($name) ?></h2>
                <p class="muted small"><?= e($config['description']) ?></p>
                <p class="small">Model <code><?= e($config['llm']['model']) ?></code></p>
            </section>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="card-grid">
        <?php foreach ($results as $res): ?>
            <section class="panel">
                <h2><?= e($res['name']) ?></h2>
                <p>
                    <span class="status-badge <?= e($res['cls']) ?>"><?= e($res['status']) ?></span>
                    <?php if ($res['ms'] !== null): ?>
                        <span class="muted small"><?= e(number_format($res['ms'])) ?> ms<?= $res['tokens'] !== null ? ', ' . e(number_format($res['tokens'])) . ' tokens' : '' ?></span>
                    <?php endif; ?>
                </p>
                <p class="muted small"><?= e($res['desc']) ?> Model <code><?= e($res['model']) ?></code></p>
                <?php if ($res['cls'] === 'success'): ?>
                    <?= example_markdown($res['response']) ?>
                <?php elseif ($res['cls'] === 'error'): ?>
                    <div class="error-box"><?= e($res['response']) ?></div>
                <?php else: ?>
                    <p class="answer-empty"><?= e($res['response']) ?></p>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php example_page_end(); ?>
