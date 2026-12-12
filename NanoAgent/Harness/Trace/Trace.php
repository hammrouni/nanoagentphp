<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Trace;

/**
 * Structured trace for NanoAgent execution (T1).
 *
 * Events carry stable run/tenant/session identity and optional principal
 * metadata so traces can be correlated with governance/audit records and
 * consumed by tests/debugging.
 */
class Trace
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    private string $traceId;

    /**
     * @param string[] $principalRoles
     * @param string[] $principalGroups
     */
    public function __construct(
        private string $tenantId,
        private string $sessionId,
        private string $runId,
        ?string $traceId = null,
        private string $principalId = '',
        private array $principalRoles = [],
        private array $principalGroups = [],
    ) {
        $traceId = $traceId !== null ? trim($traceId) : '';
        $this->traceId = $traceId !== '' ? $traceId : $this->runId;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function record(string $type, array $data = []): void
    {
        $this->events[] = [
            'traceId' => $this->traceId,
            'trace_id' => $this->traceId,
            'tenantId' => $this->tenantId,
            'tenant_id' => $this->tenantId,
            'sessionId' => $this->sessionId,
            'session_id' => $this->sessionId,
            'runId' => $this->runId,
            'run_id' => $this->runId,
            'type' => $type,
            'data' => $data,
            'timestamp' => microtime(true),
            'principal' => $this->principalMetadata(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function getTraceId(): string
    {
        return $this->traceId;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    public function getRunId(): string
    {
        return $this->runId;
    }

    /**
     * @return array{id: string, roles: string[], groups: string[]}
     */
    public function getPrincipal(): array
    {
        return $this->principalMetadata();
    }

    /**
     * @return array{id: string, roles: string[], groups: string[]}
     */
    private function principalMetadata(): array
    {
        $roles = array_values(array_filter($this->principalRoles, static fn($r): bool => is_string($r) && $r !== ''));
        $groups = array_values(array_filter($this->principalGroups, static fn($g): bool => is_string($g) && $g !== ''));

        return [
            'id' => $this->principalId,
            'roles' => $roles,
            'groups' => $groups,
        ];
    }
}
