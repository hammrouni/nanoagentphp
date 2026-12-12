<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

use NanoAgent\Contracts\Interceptor;

/**
 * G1 beforeTool policy interceptor.
 *
 * Evaluates each tool call against the configured Policy before execution.
 * Outcomes:
 * - allow: forwarded to the next interceptor / tool executor.
 * - deny: tool execution is blocked and a denial tool result is appended.
 * - require-approval: ApprovalService block-and-callback decides; on approval
 *   the call proceeds, on refusal it is denied.
 *
 * Every decision is recorded in the AuditLog when configured.
 */
final class PolicyInterceptor implements Interceptor
{
    /**
     * @param Policy $policy Rule engine evaluated at the beforeTool boundary.
     * @param ApprovalService|null $approvalService Block-and-callback approval service.
     * @param mixed $auditLogProvider Current audit log provider (callable returning ?AuditLog, AuditLog instance, or null).
     * @param mixed $contextProvider Run/principal context provider (callable returning array<string, mixed>).
     * @param mixed $resultAppender Tool-result appender (callable(toolCallId, name, content): void).
     */
    public function __construct(
        private Policy $policy,
        private ?ApprovalService $approvalService,
        private mixed $auditLogProvider,
        private mixed $contextProvider,
        private mixed $resultAppender,
    ) {}

    public function onSend(array $messages, array $tools, callable $next): array
    {
        return $next($messages, $tools);
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        return $next($messages, $onToken, $tools);
    }

    /**
     * Two passes: every call is decided (and, when needed, approved) before any
     * tool runs; then calls are executed or refused in the order the model made
     * them, so tool results land in history in call order. Consecutive allowed
     * calls are forwarded to $next as one batch.
     */
    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        /** @var array<int, array{call: array, denial: array{0: PolicyDecision, 1: string, 2: string, 3: ?array}|null}> $plan */
        $plan = [];
        $contextProvider = $this->contextProvider;
        $contextRaw = is_callable($contextProvider) ? $contextProvider() : [];
        $context = is_array($contextRaw) ? $contextRaw : [];

        foreach ($toolCalls as $toolCall) {
            if (!is_array($toolCall)) {
                continue;
            }

            $functionName = $toolCall['function']['name'] ?? '';
            $functionName = is_string($functionName) ? $functionName : '';
            $rawArgs = $toolCall['function']['arguments'] ?? '';
            $rawArgs = is_string($rawArgs) ? $rawArgs : '';
            $decodedArgs = json_decode($rawArgs, true);
            $argsAreValid = json_last_error() === JSON_ERROR_NONE && is_array($decodedArgs);
            $callId = $toolCall['id'] ?? '';
            $callId = is_string($callId) ? $callId : '';

            $policyContext = $this->buildPolicyContext($context, $functionName, $argsAreValid ? $decodedArgs : null, $callId);
            $decision = $this->normalizeDecision(
                $this->policy->decide($functionName, $policyContext),
                $functionName,
                $callId
            );

            $this->auditDecision($context, $decision, $functionName, $callId, $argsAreValid ? $decodedArgs : null);

            if ($decision->isAllow()) {
                $plan[] = ['call' => $toolCall, 'denial' => null];
                continue;
            }

            $approved = false;
            if ($decision->isRequireApproval() && $this->approvalService !== null) {
                $request = new ApprovalRequest(
                    $functionName,
                    $argsAreValid ? $decodedArgs : [],
                    $this->stringContext($context, 'run_id', $this->stringContext($context, 'runId', 'default-run')),
                    $callId,
                    $decision,
                    $policyContext
                );
                $approved = $this->approvalService->approve($request);
                $this->auditApproval($context, $decision, $request, $approved);
            }

            $plan[] = [
                'call' => $toolCall,
                'denial' => $approved ? null : [$decision, $functionName, $callId, $argsAreValid ? $decodedArgs : null],
            ];
        }

        $batch = [];
        foreach ($plan as $step) {
            if ($step['denial'] === null) {
                $batch[] = $step['call'];
                continue;
            }
            if ($batch !== []) {
                $next($batch);
                $batch = [];
            }
            [$decision, $functionName, $callId, $args] = $step['denial'];
            $this->appendDenial($decision, $functionName, $callId, $args, $context);
        }
        if ($batch !== []) {
            $next($batch);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed>|null $args
     * @return array<string, mixed>
     */
    private function buildPolicyContext(array $context, string $tool, ?array $args, string $toolCallId): array
    {
        $ctx = $context['ctx'] ?? [];
        if (!is_array($ctx)) {
            $ctx = [];
        }

        $runId = $this->stringContext($context, 'run_id', $this->stringContext($context, 'runId', 'default-run'));
        $sessionId = $this->stringContext($context, 'session_id', $this->stringContext($context, 'sessionId', ''));
        $tenantId = $this->stringContext($context, 'tenant_id', $this->stringContext($context, 'tenantId', ''));
        $traceId = $this->stringContext($context, 'trace_id', $this->stringContext($context, 'traceId', ''));

        $ctx = array_merge($ctx, [
            'run_id' => $runId,
            'runId' => $runId,
            'session_id' => $sessionId,
            'sessionId' => $sessionId,
            'tenant_id' => $tenantId,
            'tenantId' => $tenantId,
            'trace_id' => $traceId,
            'traceId' => $traceId,
        ]);

        $policyContext = array_merge($context, [
            'tool' => $tool,
            'args' => $args,
            'tool_call_id' => $toolCallId,
            'run_id' => $runId,
            'session_id' => $sessionId,
            'tenant_id' => $tenantId,
            'trace_id' => $traceId,
            'ctx' => $ctx,
        ]);

        return $policyContext;
    }

    private function normalizeDecision(mixed $decision, string $tool, string $toolCallId): PolicyDecision
    {
        if ($decision instanceof PolicyDecision) {
            return $decision;
        }

        $effect = null;
        if (is_object($decision) && property_exists($decision, 'value')) {
            $value = $decision->value;
            if (is_string($value)) {
                $effect = $value;
            }
        }

        if ($effect === PolicyDecision::ALLOW) {
            return PolicyDecision::allow('legacy.allow', '', $toolCallId, $tool);
        }
        if ($effect === PolicyDecision::REQUIRE_APPROVAL) {
            return PolicyDecision::requireApproval('legacy.require_approval', '', $toolCallId, $tool);
        }

        return PolicyDecision::deny('legacy.deny', 'Denied by policy.', $toolCallId, $tool);
    }

    private function resolveAuditLog(): ?AuditLog
    {
        $provider = $this->auditLogProvider;
        if ($provider instanceof AuditLog) {
            return $provider;
        }
        if (\is_callable($provider)) {
            $resolved = $provider();
            return $resolved instanceof AuditLog ? $resolved : null;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed>|null $args
     */
    private function auditDecision(array $context, PolicyDecision $decision, string $tool, string $toolCallId, ?array $args): void
    {
        $auditLog = $this->resolveAuditLog();
        if ($auditLog === null) {
            return;
        }

        $payload = $decision->toArray();
        $payload['tool'] = $tool;
        $payload['tool_call_id'] = $toolCallId;
        $payload['args_present'] = $args !== null;

        $auditLog->append(
            $this->stringContext($context, 'tenant_id', $this->stringContext($context, 'tenantId', 'default')),
            $this->stringContext($context, 'session_id', $this->stringContext($context, 'sessionId', 'default')),
            $this->stringContext($context, 'run_id', $this->stringContext($context, 'runId', 'default-run')),
            'policy.decision',
            $payload
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function auditApproval(array $context, PolicyDecision $decision, ApprovalRequest $request, bool $approved): void
    {
        $auditLog = $this->resolveAuditLog();
        if ($auditLog === null) {
            return;
        }

        $auditLog->append(
            $this->stringContext($context, 'tenant_id', $this->stringContext($context, 'tenantId', 'default')),
            $this->stringContext($context, 'session_id', $this->stringContext($context, 'sessionId', 'default')),
            $this->stringContext($context, 'run_id', $this->stringContext($context, 'runId', 'default-run')),
            $approved ? 'policy.approval.granted' : 'policy.approval.denied',
            [
                'rule_id' => $decision->ruleId,
                'effect' => $decision->effect,
                'tool' => $request->action,
                'tool_call_id' => $request->toolCallId,
                'run_id' => $request->runId,
                'approved' => $approved,
            ]
        );
    }

    /**
     * @param array<string, mixed>|null $args
     * @param array<string, mixed> $context
     */
    private function appendDenial(PolicyDecision $decision, string $tool, string $toolCallId, ?array $args, array $context): void
    {
        $baseReason = $decision->reason !== '' ? $decision->reason : "Tool '{$tool}' is denied by policy.";
        $message = "Denied by policy: {$baseReason} (rule {$decision->ruleId})";
        if ($decision->isRequireApproval() && $decision->reason === '') {
            $message = "Tool '{$tool}' requires approval and was not approved (rule {$decision->ruleId}).";
        }

        $payload = [
            'code' => 'tool_denied',
            'tool' => $tool,
            'message' => $message,
            'rule_id' => $decision->ruleId,
            'effect' => $decision->effect,
        ];

        $content = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resultAppender = $this->resultAppender;
        if (is_callable($resultAppender)) {
            $resultAppender($toolCallId, $tool, $content);
        }

        $auditLog = $this->resolveAuditLog();
        if ($auditLog !== null) {
            $auditLog->append(
                $this->stringContext($context, 'tenant_id', $this->stringContext($context, 'tenantId', 'default')),
                $this->stringContext($context, 'session_id', $this->stringContext($context, 'sessionId', 'default')),
                $this->stringContext($context, 'run_id', $this->stringContext($context, 'runId', 'default-run')),
                'policy.denied',
                [
                    'rule_id' => $decision->ruleId,
                    'effect' => $decision->effect,
                    'tool' => $tool,
                    'tool_call_id' => $toolCallId,
                    'reason' => $baseReason,
                    'args_present' => $args !== null,
                ]
            );
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function stringContext(array $context, string $key, string $default): string
    {
        $value = $context[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
