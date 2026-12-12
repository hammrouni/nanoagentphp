<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * Immutable result of a policy evaluation for a single tool call.
 *
 * Effect is one of allow, deny, or require-approval. rule_id identifies the
 * rule (or default.*) that produced the decision so audit entries can trace it.
 */
final class PolicyDecision
{
    public const ALLOW = 'allow';
    public const DENY = 'deny';
    public const REQUIRE_APPROVAL = 'require-approval';

    public function __construct(
        /** @readonly */ public string $effect,
        /** @readonly */ public string $ruleId,
        /** @readonly */ public string $reason = '',
        /** @readonly */ public string $toolCallId = '',
        /** @readonly */ public string $tool = '',
    ) {
    }

    /**
     * Backward-compatible access for code that read enum->value.
     */
    public function __get(string $name): mixed
    {
        if ($name === 'value') {
            return $this->effect;
        }
        throw new \InvalidArgumentException("Unknown property: {$name}");
    }

    public static function allow(string $ruleId, string $reason = '', string $toolCallId = '', string $tool = ''): self
    {
        return new self(self::ALLOW, $ruleId, $reason, $toolCallId, $tool);
    }

    public static function deny(string $ruleId, string $reason = '', string $toolCallId = '', string $tool = ''): self
    {
        return new self(self::DENY, $ruleId, $reason, $toolCallId, $tool);
    }

    public static function requireApproval(string $ruleId, string $reason = '', string $toolCallId = '', string $tool = ''): self
    {
        return new self(self::REQUIRE_APPROVAL, $ruleId, $reason, $toolCallId, $tool);
    }

    public function isAllow(): bool
    {
        return $this->effect === self::ALLOW;
    }

    public function isDeny(): bool
    {
        return $this->effect === self::DENY;
    }

    public function isRequireApproval(): bool
    {
        return $this->effect === self::REQUIRE_APPROVAL;
    }

    /**
     * @return array{effect: string, rule_id: string, reason: string, tool_call_id: string, tool: string}
     */
    public function toArray(): array
    {
        return [
            'effect' => $this->effect,
            'rule_id' => $this->ruleId,
            'reason' => $this->reason,
            'tool_call_id' => $this->toolCallId,
            'tool' => $this->tool,
        ];
    }
}
