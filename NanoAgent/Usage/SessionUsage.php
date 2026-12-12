<?php

declare(strict_types=1);

namespace NanoAgent\Usage;

/**
 * Value object representing the aggregated usage totals for a session.
 *
 * Accumulates UsageEntry instances and provides roll-up totals.
 */
class SessionUsage
{
    /**
     * @param int $inputTokens Total input tokens across all turns.
     * @param int $outputTokens Total output tokens across all turns.
     * @param int $totalTokens Total tokens across all turns.
     * @param float $estimatedCost Estimated total cost across all turns.
     */
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $totalTokens = 0,
        public float $estimatedCost = 0.0,
    ) {}

    /**
     * Add a UsageEntry to this session's totals.
     *
     * @param UsageEntry $entry The per-turn usage entry to accumulate.
     * @return self For method chaining.
     */
    public function add(UsageEntry $entry): self
    {
        $this->inputTokens += $entry->promptTokens;
        $this->outputTokens += $entry->completionTokens;
        $this->totalTokens += $entry->totalTokens;
        $this->estimatedCost += $entry->estimatedCost;

        return $this;
    }

    /**
     * Return the raw totals as an associative array for easy serialization/display.
     *
     * @return array{inputTokens: int, outputTokens: int, totalTokens: int, estimatedCost: float}
     */
    public function toArray(): array
    {
        return [
            'inputTokens' => $this->inputTokens,
            'outputTokens' => $this->outputTokens,
            'totalTokens' => $this->totalTokens,
            'estimatedCost' => $this->estimatedCost,
        ];
    }

    /**
     * Human-readable summary line for display.
     *
     * @return string
     */
    public function __toString(): string
    {
        return sprintf(
            "Tokens: %d input, %d output, %d total | Cost: $%.4f",
            $this->inputTokens,
            $this->outputTokens,
            $this->totalTokens,
            $this->estimatedCost
        );
    }
}
