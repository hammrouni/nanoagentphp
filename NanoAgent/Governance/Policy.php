<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

interface Policy
{
    /**
     * Evaluate a tool call against governance rules.
     *
     * @param array<string, mixed> $context Evaluation context. Expected keys (G1/VOS-814):
     *                                      - role: string principal role (optional)
     *                                      - roles/groups: string[] principal roles/groups (optional)
     *                                      - tool: string tool name (optional, defaults to $action)
     *                                      - args: array decoded tool arguments (optional)
     *                                      - ctx: array flat run context (tenant, session, run, env, ...) (optional)
     *                                      - tenant_id/session_id/run_id/trace_id/principal: optional metadata
     */
    public function decide(string $action, array $context): PolicyDecision;
}
