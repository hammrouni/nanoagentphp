<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Exceptions\AgentException;
use NanoAgent\Usage\RateTable;
use NanoAgent\Usage\UsageNormalizer;

/**
 * Interceptor that halts execution when a token or cost budget is exceeded.
 *
 * Adds up the tokens each provider response reports. Once the total reaches
 * maxTokens, or the estimated cost reaches maxCostUsd, the next model call or
 * tool batch throws an AgentException instead of running. The response that
 * crossed the cap is still returned, so its answer is delivered and its
 * tokens are counted in Agent::usage(); nothing new is spent after that.
 *
 * Cost is priced one of two ways:
 *   - with a RateTable (recommended): input and output tokens at the model's
 *     own rates, the same numbers Agent::usage() shows. Pass the Agent's table
 *     ($agent->rateTable()) and the model name. A response that names its own
 *     model (e.g. one served by FallbackInterceptor) is priced at that model.
 *   - with a flat costPer1kTokens for all tokens, used when no RateTable is
 *     given or the model is not in it.
 *
 * Usage:
 * ```php
 * // Token cap only.
 * $agent->middleware(new BudgetStopInterceptor(maxTokens: 20000));
 *
 * // Cost cap priced like Agent::usage().
 * $agent->middleware(new BudgetStopInterceptor(
 *     maxCostUsd: 0.50,
 *     rateTable: $agent->rateTable(),
 *     model: 'gpt-4o'
 * ));
 * ```
 *
 * The counters live in this object: one instance = one budget. Share it
 * across agents for a shared budget; call reset() to start over.
 */
final class BudgetStopInterceptor implements Interceptor
{
    private ?int $maxTokens;
    private ?float $maxCostUsd;
    private float $costPer1kTokens;
    private ?RateTable $rateTable;
    private string $model;
    private int $totalTokensUsed = 0;
    private float $totalCostUsd = 0.0;

    /**
     * @param int|null $maxTokens Stop once this many tokens are used; null = no token cap.
     * @param float|null $maxCostUsd Stop once the estimated cost reaches this (USD); null = no cost cap.
     * @param float $costPer1kTokens Flat USD per 1K tokens, used when no RateTable rate applies.
     * @param RateTable|null $rateTable Per-model input/output rates (USD per 1K tokens).
     * @param string $model Model to look up in the RateTable when the response does not name one.
     */
    public function __construct(
        ?int $maxTokens = null,
        ?float $maxCostUsd = null,
        float $costPer1kTokens = 0.0,
        ?RateTable $rateTable = null,
        string $model = ''
    ) {
        if ($maxTokens === null && $maxCostUsd === null) {
            throw new \InvalidArgumentException('Set maxTokens, maxCostUsd or both');
        }
        if ($maxTokens !== null && $maxTokens <= 0) {
            throw new \InvalidArgumentException('maxTokens must be > 0');
        }
        if ($maxCostUsd !== null && $maxCostUsd <= 0) {
            throw new \InvalidArgumentException('maxCostUsd must be > 0 when set');
        }
        if ($costPer1kTokens < 0) {
            throw new \InvalidArgumentException('costPer1kTokens must be >= 0');
        }
        if ($maxCostUsd !== null && $rateTable === null && $costPer1kTokens == 0.0) {
            throw new \InvalidArgumentException('maxCostUsd needs a price: pass rateTable (and model) or costPer1kTokens');
        }

        $this->maxTokens = $maxTokens;
        $this->maxCostUsd = $maxCostUsd;
        $this->costPer1kTokens = $costPer1kTokens;
        $this->rateTable = $rateTable;
        $this->model = $model;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        $this->checkBudget();
        $response = $next();
        $this->trackUsage($response);
        return $response;
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        $this->checkBudget();
        $response = $next();
        $this->trackUsage($response);
        return $response;
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        // Tools don't spend LLM tokens themselves, but they act on the
        // budget-exceeded response: don't run them once the cap is reached.
        $this->checkBudget();
        $next();
    }

    /**
     * True once a cap is reached; the next model call or tool batch will throw.
     */
    public function isExceeded(): bool
    {
        return ($this->maxTokens !== null && $this->totalTokensUsed >= $this->maxTokens)
            || ($this->maxCostUsd !== null && $this->totalCostUsd >= $this->maxCostUsd);
    }

    /**
     * Add one response's tokens and cost. Accepts the OpenAI shape
     * (prompt_tokens / completion_tokens / total_tokens) or the Anthropic one
     * (input_tokens / output_tokens).
     */
    private function trackUsage(array $response): void
    {
        $usage = UsageNormalizer::fromResponse($response['usage'] ?? null);
        $tokens = $usage['total_tokens'];
        if ($tokens <= 0) {
            return;
        }

        $this->totalTokensUsed += $tokens;
        $this->totalCostUsd += $this->price($response, $usage);
    }

    /**
     * @param array{prompt_tokens: int, completion_tokens: int, total_tokens: int} $usage
     */
    private function price(array $response, array $usage): float
    {
        if ($this->rateTable !== null) {
            $model = is_string($response['model'] ?? null) && $response['model'] !== ''
                ? $response['model']
                : $this->model;
            if ($this->rateTable->rateFor($model) !== null) {
                return $this->rateTable->estimateCost($model, $usage['prompt_tokens'], $usage['completion_tokens']);
            }
        }

        return ($usage['total_tokens'] / 1000) * $this->costPer1kTokens;
    }

    /**
     * Throw if a budget has been reached, before anything new is spent.
     */
    private function checkBudget(): void
    {
        if ($this->maxTokens !== null && $this->totalTokensUsed >= $this->maxTokens) {
            throw new AgentException(
                "Token budget exceeded: {$this->totalTokensUsed} / {$this->maxTokens} tokens used"
            );
        }

        if ($this->maxCostUsd !== null && $this->totalCostUsd >= $this->maxCostUsd) {
            throw new AgentException(sprintf(
                'Cost budget exceeded: $%s / $%s used',
                self::usd($this->totalCostUsd),
                self::usd($this->maxCostUsd)
            ));
        }
    }

    /** Dollar amount with enough decimals for sub-cent caps, without trailing zeros. */
    private static function usd(float $value): string
    {
        $s = rtrim(number_format($value, 6, '.', ''), '0');
        $decimals = strlen($s) - strpos($s, '.') - 1;
        return $decimals < 2 ? number_format($value, 2, '.', '') : $s;
    }

    /**
     * Get total tokens used so far.
     */
    public function getTotalTokensUsed(): int
    {
        return $this->totalTokensUsed;
    }

    /**
     * Get total cost in USD so far.
     */
    public function getTotalCostUsd(): float
    {
        return $this->totalCostUsd;
    }

    /**
     * Get the maximum token budget, if set.
     */
    public function getMaxTokens(): ?int
    {
        return $this->maxTokens;
    }

    /**
     * Get the maximum cost budget in USD, if set.
     */
    public function getMaxCostUsd(): ?float
    {
        return $this->maxCostUsd;
    }

    /**
     * Reset the budget counters (useful for testing or new conversations).
     */
    public function reset(): void
    {
        $this->totalTokensUsed = 0;
        $this->totalCostUsd = 0.0;
    }
}
