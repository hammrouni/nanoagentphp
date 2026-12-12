<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;

/**
 * Interceptor that answers repeated provider calls from a cache.
 *
 * The cache key is a hash of the exact messages and tool definitions being
 * sent (after any interceptor registered before this one changed them, e.g.
 * PII scrubbing). A hit returns the stored response without calling the
 * model; its 'usage' is zero, so Agent::usage(), BudgetStopInterceptor and
 * RateLimitInterceptor do not count tokens that were never spent, and it is
 * marked with 'cached' => true.
 *
 * Usage:
 * ```php
 * $agent->middleware(new ResponseCacheInterceptor(ttlSeconds: 3600));
 *
 * // Shared across web requests: any PSR-16 cache (Redis, APCu, files...).
 * $agent->middleware(new ResponseCacheInterceptor($psr16Cache, ttlSeconds: 3600, keyPrefix: 'gpt-4o.'));
 * ```
 *
 * The model name is not part of the key (interceptors don't see it): use a
 * different keyPrefix per model when they share a store. Only use a cache
 * when the same input may get the same answer; the default in-memory store
 * lives for one PHP process.
 *
 * Streaming: on a hit the stored text is passed to the token callback in one
 * chunk, so a streaming UI still shows the answer.
 */
final class ResponseCacheInterceptor implements Interceptor
{
    /** @var object Store with PSR-16 style get(string $key, $default = null) and set(string $key, $value, $ttl = null). */
    private object $store;

    private ?int $ttlSeconds;
    private string $keyPrefix;
    private bool $cacheToolCalls;
    private int $hits = 0;
    private int $misses = 0;

    /**
     * @param object|null $store Any object with PSR-16 style get()/set(), e.g. a
     *        Psr\SimpleCache\CacheInterface. Default: a new in-memory ArrayResponseCache.
     * @param int|null $ttlSeconds How long an entry stays valid; null = as long as the store keeps it.
     * @param string $keyPrefix Prepended to every key (PSR-16 safe characters only: A-Z a-z 0-9 _ .).
     * @param bool $cacheToolCalls Also cache responses that request tool calls. The tools still run on a hit.
     */
    public function __construct(
        ?object $store = null,
        ?int $ttlSeconds = null,
        string $keyPrefix = 'nanoagent.',
        bool $cacheToolCalls = true
    ) {
        $store ??= new ArrayResponseCache();
        if (!method_exists($store, 'get') || !method_exists($store, 'set')) {
            throw new \InvalidArgumentException('The cache store needs get($key, $default) and set($key, $value, $ttl) methods (PSR-16).');
        }
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            throw new \InvalidArgumentException('ttlSeconds must be > 0 when set');
        }
        if (preg_match('/^[A-Za-z0-9_.]*$/', $keyPrefix) !== 1) {
            throw new \InvalidArgumentException('keyPrefix may only contain A-Z, a-z, 0-9, "_" and "."');
        }

        $this->store = $store;
        $this->ttlSeconds = $ttlSeconds;
        $this->keyPrefix = $keyPrefix;
        $this->cacheToolCalls = $cacheToolCalls;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        $key = $this->key($messages, $tools);
        $cached = $this->lookup($key);
        if ($cached !== null) {
            return $cached;
        }

        $response = $next();
        $this->save($key, $response);
        return $response;
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        $key = $this->key($messages, $tools);
        $cached = $this->lookup($key);
        if ($cached !== null) {
            $content = $cached['content'] ?? '';
            if (is_string($content) && $content !== '') {
                $onToken($content);
            }
            return $cached;
        }

        $response = $next();
        $this->save($key, $response);
        return $response;
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $next();
    }

    public function getHits(): int
    {
        return $this->hits;
    }

    public function getMisses(): int
    {
        return $this->misses;
    }

    /**
     * The cache key for a request: prefix + sha256 of the messages and tools.
     */
    public function key(array $messages, array $tools): string
    {
        $payload = json_encode(
            ['messages' => $messages, 'tools' => $tools],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        return $this->keyPrefix . hash('sha256', (string) $payload);
    }

    private function lookup(string $key): ?array
    {
        $stored = $this->store->get($key);
        if (!is_array($stored) || !array_key_exists('content', $stored)) {
            $this->misses++;
            return null;
        }

        $this->hits++;
        $stored['usage'] = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        $stored['cached'] = true;
        return $stored;
    }

    private function save(string $key, array $response): void
    {
        $hasToolCalls = !empty($response['tool_calls']);
        $content = $response['content'] ?? null;

        if ($hasToolCalls && !$this->cacheToolCalls) {
            return;
        }
        // Nothing worth replaying (an empty answer is more likely a glitch than a result).
        if (!$hasToolCalls && ($content === null || $content === '')) {
            return;
        }

        unset($response['usage'], $response['cached']);
        $this->store->set($key, $response, $this->ttlSeconds);
    }
}
