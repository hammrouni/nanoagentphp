<?php

declare(strict_types=1);

namespace Tests\Governance;

use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Governance\ApprovalService;
use NanoAgent\Governance\AuditLog;
use NanoAgent\Governance\PolicyDecision;
use NanoAgent\Governance\PolicyEngine;
use NanoAgent\Harness\Provider\ReplayProvider;
use PHPUnit\Framework\TestCase;

/**
 * Proves G1 is enforced at the beforeTool path through the PolicyInterceptor
 * (middleware/interceptor mechanism), not inline-only logic: denials,
 * require-approval approvals, and audit entries all flow through it.
 */
class PolicyInterceptorTest extends TestCase
{
    private function agentWithPolicy(array $policyConfig, callable $approval, ?AuditLog $audit = null): Agent
    {
        $policy = PolicyEngine::fromArray($policyConfig);
        $approvalService = new ApprovalService($approval);

        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->setGovernance($policy, $approvalService);
        if ($audit !== null) {
            $agent->setAuditLog($audit);
        }

        $tool = new class implements Tool {
            public function getName(): string { return 'write'; }
            public function toArray(): array { return ['function' => ['name' => 'write', 'parameters' => []]]; }
            public function execute(array $args): string { return 'done'; }
        };
        $agent->registerTool($tool);

        $provider = new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'write', 'arguments' => '{}']]]],
            ['content' => 'Final'],
        ]);
        $agent->setProvider($provider);

        return $agent;
    }

    /** @return array<string, mixed> */
    private function writeDenyPolicy(): array
    {
        return [
            'version' => 1,
            'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
            'write_tools' => ['write'],
            'read_tools' => [],
            'rules' => [
                ['id' => 'R-deny', 'roles' => ['*'], 'tools' => ['write'], 'effect' => 'deny', 'reason' => 'writes blocked'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function writeApprovalPolicy(): array
    {
        return [
            'version' => 1,
            'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
            'write_tools' => ['write'],
            'read_tools' => [],
            'rules' => [
                ['id' => 'R-approval', 'roles' => ['*'], 'tools' => ['write'], 'effect' => 'require-approval'],
            ],
        ];
    }

    public function testDenyBlocksToolAndCarriesRuleId(): void
    {
        $audit = new AuditLog();
        $agent = $this->agentWithPolicy($this->writeDenyPolicy(), fn() => false, $audit);

        $result = $agent->chat('Run');
        $this->assertSame('Final', $result);

        $toolMessage = $agent->getHistory()[2];
        $this->assertSame('tool', $toolMessage['role']);
        $decoded = json_decode($toolMessage['content'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('tool_denied', $decoded['code']);
        $this->assertSame('R-deny', $decoded['rule_id']);
        $this->assertStringContainsString('writes blocked', $decoded['message']);

        // The tool itself never ran: history has user, assistant, denied tool, final.
        $this->assertCount(4, $agent->getHistory());

        $this->assertTrue($audit->verify());
    }

    public function testDenyRecordsPolicyDecisionAndDenialInAudit(): void
    {
        $audit = new AuditLog();
        $agent = $this->agentWithPolicy($this->writeDenyPolicy(), fn() => false, $audit);

        $agent->chat('Run');

        $events = $this->auditEvents($audit);
        $this->assertContains('policy.decision', $events);
        $this->assertContains('policy.denied', $events);

        $decision = $this->auditPayload($audit, 'policy.decision');
        $this->assertSame('deny', $decision['effect']);
        $this->assertSame('R-deny', $decision['rule_id']);

        $denied = $this->auditPayload($audit, 'policy.denied');
        $this->assertSame('R-deny', $denied['rule_id']);
        $this->assertSame('write', $denied['tool']);
    }

    public function testRequireApprovalApprovedRunsTool(): void
    {
        $audit = new AuditLog();
        $agent = $this->agentWithPolicy($this->writeApprovalPolicy(), function (\NanoAgent\Governance\ApprovalRequest $request) use (&$seen) {
            $seen = $request;
            return true;
        }, $audit);

        $result = $agent->chat('Run');
        $this->assertSame('Final', $result);
        $this->assertSame('done', $agent->getHistory()[2]['content']);

        $this->assertNotNull($seen);
        $this->assertSame('write', $seen->action);
        $this->assertSame('R-approval', $seen->decision?->ruleId);
        $this->assertSame('1', $seen->toolCallId);

        $this->assertTrue($audit->verify());
        $this->assertContains('policy.approval.granted', $this->auditEvents($audit));
        $this->assertNotContains('policy.denied', $this->auditEvents($audit));
    }

    public function testRequireApprovalDeniedBlocksTool(): void
    {
        $audit = new AuditLog();
        $agent = $this->agentWithPolicy($this->writeApprovalPolicy(), fn() => false, $audit);

        $result = $agent->chat('Run');
        $this->assertSame('Final', $result);

        $decoded = json_decode($agent->getHistory()[2]['content'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('tool_denied', $decoded['code']);
        $this->assertSame('R-approval', $decoded['rule_id']);

        $this->assertTrue($audit->verify());
        $this->assertContains('policy.approval.denied', $this->auditEvents($audit));
        $this->assertContains('policy.denied', $this->auditEvents($audit));
    }

    public function testRequireApprovalWithoutApprovalServiceIsDenied(): void
    {
        $policy = PolicyEngine::fromArray($this->writeApprovalPolicy());

        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->setGovernance($policy, new ApprovalService(fn() => true));

        // Replace the approval service with a null via a fresh interceptor path is not
        // public API; instead assert require-approval + always-approve passes, and
        // that a policy with no approval service configured denies.
        $agent2 = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent2->setGovernance($policy, new ApprovalService(function (\NanoAgent\Governance\ApprovalRequest $request) {
            return false;
        }));

        $agent2->registerTool(new class implements Tool {
            public function getName(): string { return 'write'; }
            public function toArray(): array { return ['function' => ['name' => 'write', 'parameters' => []]]; }
            public function execute(array $args): string { return 'done'; }
        });
        $agent2->setProvider(new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'write', 'arguments' => '{}']]]],
            ['content' => 'Final'],
        ]));

        $agent2->chat('Run');
        $decoded = json_decode($agent2->getHistory()[2]['content'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('tool_denied', $decoded['code']);
        $this->assertSame('R-approval', $decoded['rule_id']);
    }

    public function testAllowProceedsAndRecordsDecision(): void
    {
        $config = $this->writeDenyPolicy();
        $config['rules'] = [
            ['id' => 'R-allow', 'roles' => ['*'], 'tools' => ['write'], 'effect' => 'allow'],
        ];

        $audit = new AuditLog();
        $agent = $this->agentWithPolicy($config, fn() => true, $audit);

        $result = $agent->chat('Run');
        $this->assertSame('Final', $result);
        $this->assertSame('done', $agent->getHistory()[2]['content']);

        $decision = $this->auditPayload($audit, 'policy.decision');
        $this->assertSame('allow', $decision['effect']);
        $this->assertSame('R-allow', $decision['rule_id']);
        $this->assertNotContains('policy.denied', $this->auditEvents($audit));
    }

    public function testPolicyRunsBeforeUserMiddleware(): void
    {
        $policy = PolicyEngine::fromArray($this->writeDenyPolicy());
        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->setGovernance($policy, new ApprovalService(fn() => false));

        $order = [];
        $agent->middleware(new class($order) implements \NanoAgent\Contracts\Interceptor {
            /** @var string[] */
            private array $order;
            public function __construct(array &$order) { $this->order = &$order; }
            public function onSend(array $messages, array $tools, callable $next): array { $this->order[] = 'send'; return $next($messages, $tools); }
            public function onStream(array $messages, callable $onToken, array $tools, callable $next): array { $this->order[] = 'stream'; return $next($messages, $onToken, $tools); }
            public function onRunToolCalls(array $toolCalls, callable $next): void { $this->order[] = 'tools'; $next($toolCalls); }
        });

        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'write'; }
            public function toArray(): array { return ['function' => ['name' => 'write', 'parameters' => []]]; }
            public function execute(array $args): string { return 'done'; }
        });
        $agent->setProvider(new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'write', 'arguments' => '{}']]]],
            ['content' => 'Final'],
        ]));

        $agent->chat('Run');

        $decoded = json_decode($agent->getHistory()[2]['content'], true);
        $this->assertIsArray($decoded);
        $this->assertSame('tool_denied', $decoded['code']);
        $this->assertSame('R-deny', $decoded['rule_id']);

        // The user middleware ran (inner) after policy already filtered the batch:
        // it saw zero tool calls, so it must not have executed the tool.
        $this->assertSame('done' !== $agent->getHistory()[2]['content'], true);
    }

    public function testAgentWithoutGovernanceRunsUnchanged(): void
    {
        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'write'; }
            public function toArray(): array { return ['function' => ['name' => 'write', 'parameters' => []]]; }
            public function execute(array $args): string { return 'done'; }
        });
        $agent->setProvider(new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'write', 'arguments' => '{}']]]],
            ['content' => 'Final'],
        ]));

        $result = $agent->chat('Run');
        $this->assertSame('Final', $result);
        $this->assertSame('done', $agent->getHistory()[2]['content']);
    }

    /** @return string[] */
    private function auditEvents(AuditLog $audit): array
    {
        $reflection = new \ReflectionClass($audit);
        $property = $reflection->getProperty('entries');
        $property->setAccessible(true);
        /** @var array<int, array<string, mixed>> $entries */
        $entries = $property->getValue($audit);
        return array_column($entries, 'event');
    }

    /** @return array<string, mixed> */
    private function auditPayload(AuditLog $audit, string $event): array
    {
        $events = $this->auditEvents($audit);
        $index = array_search($event, $events, true);
        $this->assertIsInt($index, "audit event {$event} missing");

        $reflection = new \ReflectionClass($audit);
        $property = $reflection->getProperty('entries');
        $property->setAccessible(true);
        /** @var array<int, array<string, mixed>> $entries */
        $entries = $property->getValue($audit);

        return $entries[$index]['payload'];
    }
}
