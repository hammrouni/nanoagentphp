<?php

/**
 * NanoAgent Knowledge Base Search Example
 * 
 * Demonstrates a "Retrieval Augmented Generation" (RAG) style pattern.
 * The agent is equipped with a search tool that queries a project-specific 
 * knowledge repository (simulated) to answer sensitive or niche questions
 * without relying solely on the LLM's pre-trained knowledge.
 *
 * Optional: Set OPENAI_EMBEDDING_ENDPOINT to enable semantic search via embeddings
 * (e.g., OpenAI text-embedding-3-small). Set OPENAI_API_KEY when the endpoint requires
 * a bearer token (OpenAI, Groq, ...); local gateways such as Ollama or LM Studio work
 * without one. OPENAI_EMBEDDING_MODEL overrides the model (default text-embedding-3-small).
 * Falls back to linear keyword search if not configured, or if the embedder fails.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;

// --- 1. The Virtual Knowledge Base ---
/**
 * A simulated collection of internal company documents.
 * In a real-world scenario, this might query a SQL database or Vector Store.
 */
$knowledgeBase = [
    'policy_wfh' => [
        'title' => 'Remote Work Policy 2024',
        'content' => 'Employees are allowed to work remotely up to 3 days a week. Full remote work requires approval from a Director. Working from international locations is limited to 30 days per year due to tax implications.'
    ],
    'policy_holiday' => [
        'title' => 'Holiday Schedule 2024',
        'content' => 'The office is closed on New Year\'s Day, Memorial Day, Independence Day, Labor Day, Thanksgiving (and the day after), and Christmas Day.'
    ],
    'it_support' => [
        'title' => 'IT Support Contacts',
        'content' => 'For urgent issues, call ext 5555. For non-urgent requests, email support@company.com. Password resets can be done via portal.company.com.'
    ],
    'snacks' => [
        'title' => 'Office Kitchen Policy',
        'content' => 'Coffee and tea are free. Snacks in the blue bin are free. Unlabeled items in the fridge are cleared every Friday at 5 PM.'
    ]
];

// --- 2. Setup Embeddings (optional) ---
$logs = [];
$useEmbeddings = false;
$index = null;
$embedder = null;

$embeddingEndpoint = $_ENV['OPENAI_EMBEDDING_ENDPOINT'] ?? getenv('OPENAI_EMBEDDING_ENDPOINT') ?: '';
$embeddingApiKey = $_ENV['OPENAI_API_KEY'] ?? getenv('OPENAI_API_KEY') ?: '';
$embeddingModel = $_ENV['OPENAI_EMBEDDING_MODEL'] ?? getenv('OPENAI_EMBEDDING_MODEL') ?: 'text-embedding-3-small';

if ($embeddingEndpoint !== '') {
    try {
        $embedder = new \NanoAgent\Embedding\OpenAIEmbedder(
            endpoint: $embeddingEndpoint,
            apiKey: $embeddingApiKey,
            model: $embeddingModel
        );
        $index = new \NanoAgent\Embedding\CosineSimilarityIndex();
        
        // Embed and index all documents
        foreach ($knowledgeBase as $docId => $doc) {
            $text = $doc['title'] . ". " . $doc['content'];
            $vector = $embedder->embed($text);
            $index->add($docId, $vector);
        }
        
        $logs[] = "Embeddings enabled: indexed " . $index->count() . " documents using $embeddingModel.";
        $useEmbeddings = true;
    } catch (Throwable $e) {
        // A half-built index is useless: discard it so the tool never queries it.
        $index = null;
        $embedder = null;
        $logs[] = "Embeddings initialization failed: " . $e->getMessage() . ". Falling back to keyword search.";
    }
} else {
    $logs[] = "Embeddings not configured (set OPENAI_EMBEDDING_ENDPOINT). Using keyword search.";
}

// --- 3. Tool Definition ---
/**
 * Creates a tool that searches the knowledge base.
 * Uses semantic search via embeddings if available, otherwise keyword search.
 * Once the embedder fails, every later call uses keyword search (no repeated warnings).
 */
$searchTool = new FunctionTool(
    name: 'search_knowledge_base',
    description: 'Searches the internal company knowledge base for policy documents. Input a search query: keywords when keyword search is active, a natural-language question when semantic search is active.',
    parameters: [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string', 'description' => 'The keywords to look for in the documentation']
        ],
        'required' => ['query']
    ],
    callable: function(array $args) use ($knowledgeBase, $index, $embedder, &$useEmbeddings, &$logs) {
        $hits = [];

        if ($useEmbeddings && $index !== null && $embedder !== null) {
            try {
                $results = $index->topK($embedder->embed($args['query']), 3);
                foreach ($results as $result) {
                    $doc = $knowledgeBase[$result['docId']] ?? null;
                    if ($doc !== null) {
                        $hits[] = "Title: {$doc['title']}\nContent: {$doc['content']}\n(Similarity: " . number_format($result['score'], 3) . ")";
                    }
                }
                $logs[] = "Semantic search for '{$args['query']}': " . count($hits) . " result(s).";
                return empty($hits)
                    ? "No relevant documents found in the internal knowledge base."
                    : implode("\n\n---\n\n", $hits);
            } catch (Throwable $e) {
                // Shared by reference: later calls skip the embedder entirely.
                $useEmbeddings = false;
                $logs[] = "Semantic search failed: " . $e->getMessage() . ". Falling back to keyword search.";
            }
        }

        // Linear keyword search: the default, and the fallback after a semantic failure.
        // Score each document by how many query words it contains, so a multi-word
        // query like "remote work policy hawaii" still finds "Remote Work Policy 2024".
        $query = strtolower($args['query']);
        $stopWords = ['the', 'and', 'for', 'are', 'can', 'what', 'how', 'does', 'from', 'with', 'about', 'our', 'policy'];
        $words = array_diff(array_unique(preg_split('/[^a-z0-9]+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []), $stopWords);
        $words = array_filter($words, fn(string $w) => strlen($w) >= 3);
        $scored = [];
        foreach ($knowledgeBase as $doc) {
            $text = strtolower($doc['title'] . ' ' . $doc['content']);
            $score = count(array_filter($words, fn(string $w) => str_contains($text, $w)));
            if ($score > 0) {
                $scored[] = [$score, "Title: {$doc['title']}\nContent: {$doc['content']}"];
            }
        }
        usort($scored, fn(array $a, array $b) => $b[0] <=> $a[0]);
        $hits = array_column(array_slice($scored, 0, 3), 1);
        $logs[] = "Keyword search for '{$query}': " . count($hits) . " result(s).";
        
        if (empty($hits)) {
            return "No relevant documents found in the internal knowledge base.";
        }
        return implode("\n\n---\n\n", $hits);
    }
);

// --- 4. Agent Execution Logic ---
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

// An HR assistant that may only answer from the search results.
$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a professional HR assistant. You must ONLY answer questions based on the provided search results. If the information is not present, politely inform the user. Always cite the document title.",
    tools: [$searchTool]
);
$agent->enableActivityLogging();

$userQuestion = trim((string) ($_POST['question'] ?? 'Can I work from Hawaii for two months?'));
$response = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $userQuestion !== '') {
    try {
        $response = $agent->chat($userQuestion);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

require_once __DIR__ . '/components/layout.php';

example_page_start(
    'Knowledge base search',
    'An HR assistant answers only from a private set of documents, found through a search tool. It cites the document it used.',
    $agent
);
?>
<div class="grid-split-inv">
    <div class="stack">
        <section class="panel">
            <h2>Documents</h2>
            <p>
                <?php if ($useEmbeddings): ?>
                    <span class="status-badge success">Semantic search, <?= e($embeddingModel) ?></span>
                <?php else: ?>
                    <span class="status-badge skipped">Keyword search</span>
                <?php endif; ?>
            </p>
            <p class="panel-note">Set <code>OPENAI_EMBEDDING_ENDPOINT</code> to search by meaning with embeddings.</p>
            <ul class="doc-list stack">
                <?php foreach ($knowledgeBase as $doc): ?>
                    <li>
                        <strong><?= e($doc['title']) ?></strong>
                        <div class="muted small"><?= e($doc['content']) ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>

    <div class="stack">
        <form method="post" class="panel panel-request">
            <h2>Your question</h2>
            <div class="input-group">
                <input type="text" name="question" value="<?= e($userQuestion) ?>" aria-label="Question" required>
                <button type="submit">Ask</button>
            </div>
        </form>

        <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if ($response !== null): ?>
                <?= example_markdown($response) ?>
            <?php else: ?>
                <p class="answer-empty">Ask a question. The model calls <code>search_knowledge_base</code> and answers from what it finds, or says the documents do not cover it.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($agent->getActivityEvents()); ?>
            <?php if ($logs !== []): ?>
                <h3 class="search-log-title">Search log</h3>
                <ul class="small muted">
                    <?php foreach ($logs as $log): ?>
                        <li><?= e($log) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php example_page_end(); ?>
