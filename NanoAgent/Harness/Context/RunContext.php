<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Context;

/**
 * Immutable run context carrying tenant, session, principal, and execution-scoped data.
 *
 * @immutable Properties are @readonly (PHP 8.0 has no readonly keyword); do not modify them.
 */
class RunContext
{
    /**
     * @param array<string, mixed> $budget
     * @param array<string, mixed> $contextData
     * @param string[] $roles Principal roles.
     * @param string[] $groups Principal groups.
     */
    public function __construct(
        public string $tenantId,
        public string $sessionId,
        public string $runId,
        public string $userId,
        public array $budget,
        public ?int $deadline = null,
        public array $contextData = [],
        public string $traceId = '',
        public array $roles = [],
        public array $groups = [],
    ) {
    }

    /**
     * @return string[]
     */
    public function principalRoles(): array
    {
        return $this->roles;
    }

    /**
     * @return string[]
     */
    public function principalGroups(): array
    {
        return $this->groups;
    }
}
