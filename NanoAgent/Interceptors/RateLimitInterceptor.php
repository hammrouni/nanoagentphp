<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Usage\UsageNormalizer;

/**
 * Interceptor that keeps provider calls under a request and/or token rate.
 *
 * A sliding window of `perSeconds` (default 60) counts the requests made and
 * the tokens the responses reported. Before each call, if the window is full,
 * the interceptor waits until there is room, up to `maxWaitSeconds`. If that
 * is not enough it throws a ProviderException with code 429, the same thing a
 * vendor's rate limit would produce, so RetryInterceptor or FallbackInterceptor
 * registered outside it can react.
 *
 * Usage:
 * ```php
 * // At most 30 requests and 50,000 tokens per minute; wait up to 10 s for room.
 * $agent->middleware(new RateLimitInterceptor(maxRequests: 30, maxTokens: 50000, maxWaitSeconds: 10));
 * ```
 *
 * Scope: the window lives in this object, so it limits calls made through it
 * within one PHP process (a CLI script, worker or queue consumer, or several
 * agents sharing one instance). It does not coordinate separate web requests;
 * use a shared limiter (Redis, API gateway) for that.
 *
 * Tokens are only known after a response, so a single large call can overshoot
 * `maxTokens`; the next call then waits until those tokens leave the window.
 */
final class RateLimitInterceptor implements Interceptor
{
    private ?int $maxRequests;
    private ?int $maxTokens;
    private float $perSeconds;
    private float $maxWaitSeconds;

    /** @var callable(): float */
    private $clock;

    /** @var callable(float): void */
    private $sleep;

    /** @var list<float> Start times of requests in the window. */
    private array $requests = [];

    /** @var list<array{0: float, 1: int}> [time, tokens] of responses in the window. */
    private array $tokens = [];

    private float $totalWaitSeconds = 0.0;

    /**
     * @param int|null $maxRequests Max requests per window; null = no request limit.
     * @param int|null $maxTokens Max reported tokens per window; null = no token limit.
     * @param float $perSeconds Window length in seconds.
     * @param float $maxWaitSeconds How long one call may wait for room; 0 = never wait, throw at once.
     * @param (callable(): float)|null $clock Current time in seconds (tests). Default microtime(true).
     * @param (callable(float): void)|null $sleep Sleeps for the given seconds (tests). Default usleep().
     */
    public function __construct(
        ?int $maxRequests = null,
        ?int $maxTokens = null,
        float $perSeconds = 60.0,
        float $maxWaitSeconds = 60.0,
        ?callable $clock = null,
        ?callable $sleep = null
    ) {
        if ($maxRequests === null && $maxTokens === null) {
            throw new \InvalidArgumentException('Set maxRequests, maxTokens or both');
        }
        if ($maxRequests !== null && $maxRequests <= 0) {
            throw new \InvalidArgumentException('maxRequests must be > 0');
        }
        if ($maxTokens !== null && $maxTokens <= 0) {
            throw new \InvalidArgumentException('maxTokens must be > 0');
        }
        if ($perSeconds <= 0) {
            throw new \InvalidArgumentException('perSeconds must be > 0');
        }
        if ($maxWaitSeconds < 0) {
            throw new \InvalidArgumentException('maxWaitSeconds must be >= 0');
        }

        $this->maxRequests = $maxRequests;
        $this->maxTokens = $maxTokens;
        $this->perSeconds = $perSeconds;
        $this->maxWaitSeconds = $maxWaitSeconds;
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        return $this->limited($next);
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        return $this->limited($next);
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $next();
    }

    /**
     * Total seconds this interceptor has spent waiting for room.
     */
    public function getTotalWaitSeconds(): float
    {
        return $this->totalWaitSeconds;
    }

    /**
     * Requests currently counted in the window.
     */
    public function getRequestsInWindow(): int
    {
        $this->prune(($this->clock)());
        return count($this->requests);
    }

    /**
     * Tokens currently counted in the window.
     */
    public function getTokensInWindow(): int
    {
        $this->prune(($this->clock)());
        return array_sum(array_column($this->tokens, 1));
    }

    /**
     * @param callable(): array $next
     */
    private function limited(callable $next): array
    {
        $this->acquire();
        $response = $next();

        $tokens = UsageNormalizer::fromResponse($response['usage'] ?? null)['total_tokens'];
        if ($tokens > 0) {
            $this->tokens[] = [($this->clock)(), $tokens];
        }

        return $response;
    }

    /**
     * Wait until the window has room for one more request, then record it.
     *
     * @throws ProviderException (429) when the wait would exceed maxWaitSeconds.
     */
    private function acquire(): void
    {
        $waited = 0.0;

        while (true) {
            $now = ($this->clock)();
            $this->prune($now);
            $wait = $this->secondsUntilRoom($now);

            if ($wait <= 0.0) {
                $this->requests[] = $now;
                return;
            }

            if ($waited + $wait > $this->maxWaitSeconds) {
                throw new ProviderException(sprintf(
                    'Rate limit reached (%s per %ss); room in %.1fs, max wait %ss',
                    $this->describeLimits(),
                    self::num($this->perSeconds),
                    $wait,
                    self::num($this->maxWaitSeconds)
                ), 429);
            }

            ($this->sleep)($wait);
            $waited += $wait;
            $this->totalWaitSeconds += $wait;
        }
    }

    /**
     * Seconds until both limits allow another request; 0 when they already do.
     */
    private function secondsUntilRoom(float $now): float
    {
        $wait = 0.0;

        if ($this->maxRequests !== null && count($this->requests) >= $this->maxRequests) {
            // The oldest requests must leave until one slot is free.
            $index = count($this->requests) - $this->maxRequests;
            $wait = max($wait, $this->requests[$index] + $this->perSeconds - $now);
        }

        if ($this->maxTokens !== null) {
            $used = array_sum(array_column($this->tokens, 1));
            foreach ($this->tokens as [$time, $tokens]) {
                if ($used < $this->maxTokens) {
                    break;
                }
                // This entry has to expire before usage drops below the cap.
                $used -= $tokens;
                $wait = max($wait, $time + $this->perSeconds - $now);
            }
        }

        // A tiny margin so the entry has really left the window when we wake up.
        return $wait > 0.0 ? $wait + 0.001 : 0.0;
    }

    private function prune(float $now): void
    {
        $cutoff = $now - $this->perSeconds;
        $this->requests = array_values(array_filter($this->requests, static fn(float $t): bool => $t > $cutoff));
        $this->tokens = array_values(array_filter($this->tokens, static fn(array $e): bool => $e[0] > $cutoff));
    }

    private function describeLimits(): string
    {
        $parts = [];
        if ($this->maxRequests !== null) {
            $parts[] = "{$this->maxRequests} requests";
        }
        if ($this->maxTokens !== null) {
            $parts[] = "{$this->maxTokens} tokens";
        }
        return implode(' / ', $parts);
    }

    private static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
