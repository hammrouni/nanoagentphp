<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

/**
 * In-memory store for ResponseCacheInterceptor, with optional per-entry TTL.
 *
 * Its get()/set()/delete()/clear() follow PSR-16 (simple cache) semantics, so
 * a real PSR-16 cache (Redis, APCu, files) can replace it without code changes.
 * Entries live as long as this object: within one PHP process only.
 */
final class ArrayResponseCache
{
    /** @var array<string, array{0: mixed, 1: ?float}> key => [value, expiresAt] */
    private array $items = [];

    /** @var callable(): float */
    private $clock;

    /**
     * @param (callable(): float)|null $clock Current time in seconds (tests). Default microtime(true).
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        if (!array_key_exists($key, $this->items)) {
            return $default;
        }
        [$value, $expiresAt] = $this->items[$key];
        if ($expiresAt !== null && ($this->clock)() >= $expiresAt) {
            unset($this->items[$key]);
            return $default;
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @param int|\DateInterval|null $ttl Seconds (or interval) to keep the entry; null = forever.
     */
    public function set(string $key, $value, $ttl = null): bool
    {
        if ($ttl instanceof \DateInterval) {
            $ttl = (new \DateTimeImmutable('@0'))->add($ttl)->getTimestamp();
        }
        if ($ttl !== null && $ttl <= 0) {
            unset($this->items[$key]);
            return true;
        }
        $this->items[$key] = [$value, $ttl === null ? null : ($this->clock)() + $ttl];
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->items = [];
        return true;
    }

    /**
     * Number of stored entries (expired ones included until they are read).
     */
    public function count(): int
    {
        return count($this->items);
    }
}
