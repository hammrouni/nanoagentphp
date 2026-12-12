<?php

declare(strict_types=1);

namespace NanoAgent\Usage;

/**
 * Rate table mapping model names to per-1K-token costs (input/output).
 *
 * A small, editable, built-in table of common model rates. Rates are expressed
 * in USD per 1000 tokens. Models not in the table yield null from rateFor(),
 * and their estimated cost is 0.0 (never fabricated).
 */
class RateTable
{
    /**
     * @var array<string, array{input: float, output: float}> model => cost per 1K tokens
     */
    private array $rates;

    /**
     * @param array<string, array{input: float, output: float}>|null $rates
     *        Optional initial rates. When null, the built-in defaults are used.
     */
    public function __construct(?array $rates = null)
    {
        $this->rates = $rates ?? self::defaultRates();
    }

    /**
     * Built-in default rates for common models (USD per 1K tokens).
     *
     * @return array<string, array{input: float, output: float}>
     */
    public static function defaultRates(): array
    {
        return [
            'gpt-4o' => ['input' => 0.0025, 'output' => 0.01],
            'gpt-4o-mini' => ['input' => 0.00015, 'output' => 0.0006],
            'gpt-3.5-turbo' => ['input' => 0.0005, 'output' => 0.0015],
            'claude-3-5-sonnet-20240620' => ['input' => 0.003, 'output' => 0.015],
            'claude-3-haiku-20240307' => ['input' => 0.00025, 'output' => 0.00125],
            'llama-3.3-70b-versatile' => ['input' => 0.00059, 'output' => 0.00079],
            'deepseek-chat' => ['input' => 0.00027, 'output' => 0.0011],
        ];
    }

    /**
     * Look up the rate for a model.
     *
     * @param string $model The model identifier.
     * @return array{input: float, output: float}|null The per-1K costs, or null if unknown.
     */
    public function rateFor(string $model): ?array
    {
        return $this->rates[$model] ?? null;
    }

    /**
     * Estimate the cost for a given number of input/output tokens.
     *
     * @param string $model The model identifier.
     * @param int $inputTokens Number of input tokens.
     * @param int $outputTokens Number of output tokens.
     * @return float Estimated cost in USD. 0.0 when the model is not in the table.
     */
    public function estimateCost(string $model, int $inputTokens, int $outputTokens): float
    {
        $rate = $this->rateFor($model);
        if ($rate === null) {
            return 0.0;
        }

        return ($inputTokens / 1000) * $rate['input']
            + ($outputTokens / 1000) * $rate['output'];
    }

    /**
     * Set (or replace) the rate for a single model at runtime.
     *
     * @param string $model The model identifier.
     * @param float $inputCost Cost per 1K input tokens.
     * @param float $outputCost Cost per 1K output tokens.
     */
    public function setRate(string $model, float $inputCost, float $outputCost): void
    {
        $this->rates[$model] = ['input' => $inputCost, 'output' => $outputCost];
    }

    /**
     * Remove a model's rate from the table.
     *
     * @param string $model The model identifier.
     */
    public function removeRate(string $model): void
    {
        unset($this->rates[$model]);
    }

    /**
     * Return the full current rate table (a copy).
     *
     * @return array<string, array{input: float, output: float}>
     */
    public function all(): array
    {
        return $this->rates;
    }
}
