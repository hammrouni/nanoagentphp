<?php

/**
 * NanoAgent Advanced Tools Web Example
 * 
 * This example demonstrates complex multi-step tool usage within a web interface.
 * It simulates a real-world scenario (inventory management) where an agent must
 * query state, make decisions, and perform actions (ordering) that mutate state.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Tools\FunctionTool;

// --- Simulated Database & Business Logic ---
/**
 * Simple in-memory product database to simulate real-world data persistence.
 */
class ProductDatabase {
    private array $products = [
        'p1' => ['name' => 'Quantum Laptop', 'price' => 1500, 'stock' => 5],
        'p2' => ['name' => 'Nano Phone', 'price' => 800, 'stock' => 0],
        'p3' => ['name' => 'AI Headset', 'price' => 300, 'stock' => 12],
    ];

    /**
     * Retrieve a product by its ID.
     */
    public function getProduct(string $id): ?array 
    { 
        return $this->products[$id] ?? null; 
    }

    /**
     * Search for products with names containing the query string.
     */
    public function search(string $query): array 
    {
        $results = [];
        foreach ($this->products as $id => $p) {
            if (stripos($p['name'], $query) !== false) {
                $results[$id] = $p;
            }
        }
        return $results;
    }

    /**
     * Mutate state by placing an order for a product.
     */
    public function order(string $id, int $quantity): string 
    {
        if (!isset($this->products[$id])) {
            return "Error: Product not found.";
        }
        if ($this->products[$id]['stock'] < $quantity) {
            return "Error: Insufficient stock.";
        }
        $this->products[$id]['stock'] -= $quantity;
        return "Success: Ordered $quantity of {$this->products[$id]['name']}. New stock: {$this->products[$id]['stock']}";
    }

    /**
     * Get the entire inventory list.
     */
    public function getInventory(): array 
    { 
        return $this->products; 
    }
}

// Initialize the simulated database.
$db = new ProductDatabase();

// Define a tool for searching the product catalog.
$searchTool = new FunctionTool(
    name: 'search_products',
    description: 'Search for products by name in the store inventory.',
    parameters: [
        'type' => 'object', 
        'properties' => ['query' => ['type' => 'string', 'description' => 'The product name or keyword to search for']], 
        'required' => ['query'],
        'additionalProperties' => false
    ],
    callable: fn(array $args) => $db->search($args['query'])
);

// Define a tool for placing orders.
$orderTool = new FunctionTool(
    name: 'place_order',
    description: 'Place an order for a specific product by its ID.',
    parameters: [
        'type' => 'object', 
        'properties' => [
            'product_id' => ['type' => 'string', 'description' => 'The unique ID of the product'], 
            'quantity' => ['type' => 'integer', 'description' => 'How many units to purchase']
        ], 
        'required' => ['product_id', 'quantity'],
        'additionalProperties' => false
    ],
    callable: fn(array $args) => $db->order($args['product_id'], $args['quantity'])
);

// --- Agent setup ---
$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];

$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

$agent = new Agent(
    llm: $llmConfig,
    systemPrompt: "You are a helpful retail sales assistant. You have access to tools 'search_products' and 'place_order'. You MUST use these tools to check availability and place orders. Do not guess stock levels.",
    tools: [$searchTool, $orderTool]
);
$agent->enableActivityLogging();

// Stock before the run, to compare with the stock after it.
$before = $db->getInventory();

$userRequest = trim((string) ($_POST['request'] ?? 'I want to buy 2 Quantum Laptops. Check stock and order.'));
$agentResponse = null;
$error = null;

// --- Run on submit: the model searches, decides, then orders through the tools ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $userRequest !== '') {
    try {
        $agentResponse = $agent->chat($userRequest);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$inventory = $db->getInventory();

require_once __DIR__ . '/components/layout.php';

example_page_start(
    'Advanced tools',
    'A sales assistant searches the catalog and places orders through two tools. Orders change the stock, so you can see what the tools did.',
    $agent
);
?>

<div class="grid-split">
    <div class="stack">
        <form method="post" class="panel panel-request">
            <h2>Your request</h2>
            <label class="field">
                <span>Message to the sales assistant</span>
                <textarea name="request" rows="3" required><?= e($userRequest) ?></textarea>
                <small>Try ordering more than is in stock, or the Nano Phone (out of stock).</small>
            </label>
            <div class="form-actions">
                <button type="submit">Send request</button>
            </div>
        </form>

        <?php example_error($error, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if ($agentResponse !== null): ?>
                <?= example_markdown($agentResponse) ?>
            <?php else: ?>
                <p class="answer-empty">Send the request. The model calls <code>search_products</code> to find the item, then <code>place_order</code> if there is stock.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>What the agent did</h2>
            <?php example_timeline($agent->getActivityEvents()); ?>
        </section>
    </div>

    <section class="panel">
        <h2>Inventory</h2>
        <p class="panel-note">Stock starts fresh on each request. <code>place_order</code> lowers it.</p>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr><th>Product</th><th>ID</th><th class="num">Price</th><th class="num">Before</th><th class="num">After</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($inventory as $id => $p): ?>
                    <tr>
                        <td><?= e($p['name']) ?></td>
                        <td><code><?= e($id) ?></code></td>
                        <td class="num">$<?= e($p['price']) ?></td>
                        <td class="num"><?= e($before[$id]['stock']) ?></td>
                        <td class="num <?= $p['stock'] > 0 ? 'stock-good' : 'stock-low' ?>"><?= e($p['stock']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php example_page_end(); ?>
