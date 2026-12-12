<?php

/**
 * NanoAgent agent chain.
 *
 * A multi-agent workflow where the output of one agent becomes the input of
 * the next, using Orchestrator::run(). Workflow: Researcher agent, then Writer agent.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Orchestrator;
use NanoAgent\Tools\FunctionTool;

// 1. A mock research tool the Researcher calls.
$researchTool = new FunctionTool(
    name: 'fetch_topic_facts',
    description: 'Retrieves interesting facts about a given topic.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'topic' => ['type' => 'string', 'description' => 'The subject to research'],
        ],
        'required' => ['topic'],
    ],
    callable: function (array $args) {
        $topic = strtolower($args['topic']);
        $knowledge = [
            'php' => [
                'Created by Rasmus Lerdorf in 1994.',
                'Originally stood for Personal Home Page.',
                'Powers over 75% of all websites with a known server-side programming language.',
                'The latest version is 8.4.',
            ],
            'ai' => [
                'The term Artificial Intelligence was coined in 1956.',
                'Neural networks are inspired by the human brain.',
                'Generative AI creates new content from existing patterns.',
                'Transformer architecture (2017) revolutionized natural language processing.',
            ],
        ];

        return $knowledge[$topic] ?? ["No specific facts found for '{$topic}', but it is an interesting subject!"];
    }
);

$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? '',
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

// 2. The Researcher gathers facts with the tool.
$researcher = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a research specialist. Use the 'fetch_topic_facts' tool to gather raw data about the request. Return only the collected facts in a list.",
    tools: [$researchTool]
);
$researcher->enableActivityLogging();

// 3. The Writer turns the facts into a post.
$writer = new Agent(
    llm: $llmConfig,
    systemPrompt: 'You are a creative content writer. Transform raw research facts into an engaging, professional social media post with hashtags. Do not invent facts that were not provided in the research.'
);
$writer->enableActivityLogging();

$topic = trim((string) ($_GET['topic'] ?? 'PHP'));
$researchResults = null;
$finalPost = null;
$error = null;

// 4. Run the chain on submit. The Writer receives
// "Write a post based on these facts:\n\n" . <Researcher output>.
if (isset($_GET['topic']) && $topic !== '') {
    try {
        $chainResult = Orchestrator::run(
            [$researcher, $writer],
            "Research the topic: $topic",
            [
                'input_prefixes' => [
                    1 => "Write a post based on these facts:\n\n",
                ],
            ]
        );
        $researchResults = $chainResult['results'][0]['output'] ?? '';
        $finalPost = $chainResult['final_output'];
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

example_page_start(
    'Agent chain',
    'A researcher agent gathers facts with a tool, then Orchestrator::run() hands its output to a writer agent that turns it into a post.',
    $llmConfig
);
?>

<form method="get" class="panel panel-request">
    <h2>Your request</h2>
    <p class="panel-note">The research tool knows facts about PHP and AI. Any other topic gets a placeholder fact.</p>
    <label class="field">
        <span>Topic</span>
        <div class="input-group">
            <input type="text" name="topic" value="<?= e($topic) ?>" placeholder="PHP or AI" required>
            <button type="submit">Run chain</button>
        </div>
    </label>
</form>

<?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

<div class="stack">
<div class="grid-split-inv">
    <section class="panel">
        <h2>Step 1: Researcher</h2>
        <?php if ($researchResults !== null): ?>
            <?= example_markdown($researchResults) ?>
        <?php else: ?>
            <p class="answer-empty">Run the chain. The researcher calls <code>fetch_topic_facts</code> and returns the facts as a list.</p>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Step 2: Writer</h2>
        <?php if ($finalPost !== null): ?>
            <?= example_markdown($finalPost) ?>
        <?php else: ?>
            <p class="answer-empty">The writer's post appears here, built only from the researcher's facts.</p>
        <?php endif; ?>
    </section>
</div>

<div class="grid-split-inv">
    <section class="panel">
        <h2>What the researcher did</h2>
        <?php example_timeline($researcher->getActivityEvents()); ?>
    </section>
    <section class="panel">
        <h2>What the writer did</h2>
        <?php example_timeline($writer->getActivityEvents(), 'The writer runs after the researcher.'); ?>
    </section>
</div>
</div>

<?php example_page_end(); ?>
