<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * @immutable Properties are @readonly (PHP 8.0 has no readonly keyword); do not modify them.
 */
class ApprovalRequest
{
    /**
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $action,
        public array $parameters,
        public string $runId,
        public string $toolCallId = '',
        public ?PolicyDecision $decision = null,
        public array $context = [],
    ) {}
}
