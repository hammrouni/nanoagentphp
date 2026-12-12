<?php

/**
 * NanoAgent Cost Accounting (CLI)
 *
 * Asks the configured model a few questions in one conversation and prints
 * the tokens and estimated cost of each response, then the session roll-up
 * from Agent::usage(). Browser version: cost_accounting_demo.php.
 *
 * Run:
 *   php examples/cost_accounting.php
 *   php examples/cost_accounting.php 0.29 0.59    # your price, USD per 1M input / output tokens
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';

use NanoAgent\Agent;
use NanoAgent\Usage\UsageEntry;

if (PHP_SAPI !== 'cli') {
    header('Location: cost_accounting_demo.php');
    exit;
}

$configFile = __DIR__ . '/../NanoAgent/config.php';
$config = file_exists($configFile) ? require $configFile : [];
$llmConfig = [
    'provider' => $config['provider'] ?? 'groq',
    'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
    'api_key'  => $config['api_key']  ?? ''
] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint
$model = $llmConfig['model'];

$agent = new Agent(llm: $llmConfig, systemPrompt: 'You are a concise assistant. Answer in one or two sentences.');

// Vendors publish prices per 1M tokens; the RateTable takes USD per 1K tokens.
if (isset($argv[1], $argv[2])) {
    $agent->rateTable()->setRate($model, (float) $argv[1] / 1000, (float) $argv[2] / 1000);
}

$rate = $agent->rateTable()->rateFor($model);
echo "Model: $model ({$llmConfig['provider']})\n";
echo $rate === null
    ? "Price: not in the rate table, cost will be \$0. Pass your price: php examples/cost_accounting.php <in per 1M> <out per 1M>\n\n"
    : sprintf("Price: \$%s in / \$%s out per 1K tokens\n\n", $rate['input'], $rate['output']);

$agent->setEventHandler(function (string $event, $data): void {
    if ($event === 'usage' && $data instanceof UsageEntry) {
        printf("   [usage] %d in / %d out / %d total tokens, \$%.6f\n",
            $data->promptTokens, $data->completionTokens, $data->totalTokens, $data->estimatedCost);
    }
});

try {
    foreach (['What is PHP?', 'Who created it?', 'Name one popular PHP framework.'] as $question) {
        echo "You: $question\n";
        echo "Assistant: " . trim($agent->chat($question)) . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

$usage = $agent->usage();
echo "\nSession usage (Agent::usage())\n";
echo "  Input tokens:   {$usage->inputTokens}\n";
echo "  Output tokens:  {$usage->outputTokens}\n";
echo "  Total tokens:   {$usage->totalTokens}\n";
printf("  Estimated cost: \$%.6f\n", $usage->estimatedCost);
