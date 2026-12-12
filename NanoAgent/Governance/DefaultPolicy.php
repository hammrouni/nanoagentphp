<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * Deny-by-default policy. Used when no policy engine is configured.
 *
 * Returns a DENY decision with rule_id "default.deny" so audit trails always
 * carry a rule identifier.
 */
class DefaultPolicy implements Policy
{
    /**
     * @param array<string, mixed> $context
     */
    public function decide(string $action, array $context): PolicyDecision
    {
        $tool = isset($context['tool']) && is_string($context['tool']) ? $context['tool'] : $action;
        $toolCallId = isset($context['tool_call_id']) && is_string($context['tool_call_id']) ? $context['tool_call_id'] : '';
        return PolicyDecision::deny('default.deny', 'Denied by default policy.', $toolCallId, $tool);
    }
}
