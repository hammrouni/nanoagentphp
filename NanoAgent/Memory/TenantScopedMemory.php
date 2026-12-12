<?php

declare(strict_types=1);

namespace NanoAgent\Memory;

use InvalidArgumentException;
use NanoAgent\Contracts\Memory;

/**
 * Tenant-isolating memory decorator (G9).
 *
 * Scopes all operations by tenant and session so one tenant cannot read or
 * write another tenant's data, even when the same underlying store is shared.
 */
final class TenantScopedMemory implements Memory
{
    private string $tenantId;

    public function __construct(
        private Memory $inner,
        string $tenantId,
    ) {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            throw new InvalidArgumentException('TenantScopedMemory requires a non-empty tenantId.');
        }
        $this->tenantId = $tenantId;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function load(string $sessionId): array
    {
        return $this->inner->load($this->scopedSessionId($sessionId));
    }

    public function save(string $sessionId, array $history): void
    {
        $this->inner->save($this->scopedSessionId($sessionId), $history);
    }

    public function clear(string $sessionId): void
    {
        $this->inner->clear($this->scopedSessionId($sessionId));
    }

    /**
     * Build a deterministic, collision-resistant storage key scoped to tenant+session.
     *
     * Uses SHA-256 hashes to stay within PdoMemory's VARCHAR(255) session_id limit
     * while preventing cross-tenant key collisions.
     */
    private function scopedSessionId(string $sessionId): string
    {
        if ($sessionId === '') {
            throw new InvalidArgumentException('TenantScopedMemory requires a non-empty sessionId.');
        }

        return 'tenant:' . hash('sha256', $this->tenantId)
            . ':session:' . hash('sha256', $sessionId)
            . ':v1';
    }
}
