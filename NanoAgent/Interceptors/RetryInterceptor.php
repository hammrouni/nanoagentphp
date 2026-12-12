<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Exceptions\ProviderException;

/**
 * Interceptor that retries failed provider requests with exponential backoff.
 * 
 * Only retries on ProviderException. Other exceptions are propagated immediately.
 * 
 * Usage:
 * ```php
 * $agent->middleware(new RetryInterceptor(
 *     maxRetries: 3,
 *     baseDelayMs: 1000,
 *     maxDelayMs: 30000,
 *     backoffMultiplier: 2.0
 * ));
 * ```
 */
final class RetryInterceptor implements Interceptor
{
    private int $maxRetries;
    private int $baseDelayMs;
    private int $maxDelayMs;
    private float $backoffMultiplier;

    public function __construct(
        int $maxRetries = 3,
        int $baseDelayMs = 1000,
        int $maxDelayMs = 30000,
        float $backoffMultiplier = 2.0
    ) {
        if ($maxRetries < 0) {
            throw new \InvalidArgumentException('maxRetries must be >= 0');
        }
        if ($baseDelayMs <= 0) {
            throw new \InvalidArgumentException('baseDelayMs must be > 0');
        }
        if ($maxDelayMs < $baseDelayMs) {
            throw new \InvalidArgumentException('maxDelayMs must be >= baseDelayMs');
        }
        // 1.0 is a valid (constant-delay) policy; only a multiplier below 1 would
        // make the delay shrink with every attempt.
        if ($backoffMultiplier < 1.0) {
            throw new \InvalidArgumentException('backoffMultiplier must be >= 1.0');
        }

        $this->maxRetries = $maxRetries;
        $this->baseDelayMs = $baseDelayMs;
        $this->maxDelayMs = $maxDelayMs;
        $this->backoffMultiplier = $backoffMultiplier;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        return $this->executeWithRetry($next);
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        return $this->executeWithRetry($next);
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $this->executeWithRetry($next);
    }

    /**
     * Execute a callable with retry logic.
     * 
     * @param callable $next The operation to execute
     * @return mixed The result of the operation
     * @throws \Throwable If all retries are exhausted
     */
    private function executeWithRetry(callable $next): mixed
    {
        $attempt = 0;
        $lastException = null;

        while (true) {
            try {
                return $next();
            } catch (ProviderException $e) {
                $lastException = $e;
                $attempt++;

                if ($attempt > $this->maxRetries) {
                    // All retries exhausted, propagate the exception
                    throw $e;
                }

                // Calculate delay with exponential backoff
                $delayMs = min(
                    (int) ($this->baseDelayMs * pow($this->backoffMultiplier, $attempt - 1)),
                    $this->maxDelayMs
                );

                // Add some jitter (±10%)
                $jitter = (int) ($delayMs * 0.1 * (random_int(-10, 10) / 10));
                $delayMs = max(0, $delayMs + $jitter);

                usleep($delayMs * 1000); // Convert to microseconds
            }
        }
    }

    /**
     * Get the maximum number of retries.
     */
    public function getMaxRetries(): int
    {
        return $this->maxRetries;
    }

    /**
     * Get the base delay in milliseconds.
     */
    public function getBaseDelayMs(): int
    {
        return $this->baseDelayMs;
    }

    /**
     * Get the maximum delay in milliseconds.
     */
    public function getMaxDelayMs(): int
    {
        return $this->maxDelayMs;
    }

    /**
     * Get the backoff multiplier.
     */
    public function getBackoffMultiplier(): float
    {
        return $this->backoffMultiplier;
    }
}
