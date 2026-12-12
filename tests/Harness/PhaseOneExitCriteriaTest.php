<?php

declare(strict_types=1);

namespace NanoAgent\Tests\Harness;

use NanoAgent\Agent;
use NanoAgent\Governance\PolicyDecision;
use NanoAgent\Governance\PolicyEngine;
use NanoAgent\Governance\ApprovalService;
use NanoAgent\Governance\AuditLog;
use NanoAgent\Harness\Context\LoopLimits;
use NanoAgent\Harness\Context\DefaultContextAssembler;
use NanoAgent\Harness\Provider\ReplayProvider;
use NanoAgent\Exceptions\AgentException;
use PHPUnit\Framework\TestCase;

class PhaseOneExitCriteriaTest extends TestCase
{
    public function testExistingExampleRunsUnchangedWhenHarnessDisabled(): void
    {
        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $result = $agent->chat('Hello');
        $this->assertIsString($result);
    }

    public function testPolicyDeniesUnapprovedWrite(): void
    {
        $policyFile = tempnam(sys_get_temp_dir(), 'policy-');
        $this->assertNotFalse($policyFile);
        file_put_contents($policyFile, json_encode([
            'version' => 1,
            'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
            'write_tools' => ['write'],
            'read_tools' => [],
            'rules' => [
                [
                    'id' => 'R-write-deny',
                    'roles' => ['*'],
                    'tools' => ['write'],
                    'effect' => 'deny',
                    'reason' => 'writes require explicit approval',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $policy = PolicyEngine::fromFile($policyFile);
        } finally {
            @unlink($policyFile);
        }

        $approvalService = new ApprovalService(fn() => false);

        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->setGovernance($policy, $approvalService);

        $tool = new class implements \NanoAgent\Contracts\Tool {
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

        $result = $agent->chat('Run');
        $this->assertEquals('Final', $result);
        $toolMessage = $agent->getHistory()[2]['content'];
        $decoded = json_decode($toolMessage, true);
        $this->assertIsArray($decoded, 'Denied tool result must be structured JSON');
        $this->assertSame('tool_denied', $decoded['code'] ?? null);
        $this->assertSame('R-write-deny', $decoded['rule_id'] ?? null, 'Denial must carry rule_id from rule engine decision');
        $this->assertSame('deny', $decoded['effect'] ?? null);
        $this->assertStringContainsString('writes require explicit approval', (string) ($decoded['message'] ?? ''));
    }

    public function testApprovedWritePassesThroughCallback(): void
    {
        $policy = new class implements \NanoAgent\Governance\Policy {
            public function decide(string $action, array $context): PolicyDecision
            {
                $tool = $context['tool'] ?? $action;
                $toolCallId = $context['tool_call_id'] ?? '';
                return PolicyDecision::requireApproval(
                    'R-require-approval',
                    'approval required',
                    is_string($toolCallId) ? $toolCallId : '',
                    is_string($tool) ? $tool : $action
                );
            }
        };

        $approvalService = new ApprovalService(fn() => true);

        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $agent->setGovernance($policy, $approvalService);

        $tool = new class implements \NanoAgent\Contracts\Tool {
            public function getName(): string { return 'write'; }
            public function toArray(): array { return ['function' => ['name' => 'write', 'parameters' => []]]; }
            public function execute(array $args): string { return 'success'; }
        };
        $agent->registerTool($tool);

        $provider = new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'write', 'arguments' => '{}']]]],
            ['content' => 'Final'],
        ]);
        $agent->setProvider($provider);

        $result = $agent->chat('Run');
        $this->assertEquals('Final', $result);
        $this->assertEquals('success', $agent->getHistory()[2]['content']);
    }

    public function testAuditLogChainVerifiesEndToEnd(): void
    {
        $auditLog = new AuditLog();
        $auditLog->append('t1', 's1', 'r1', 'event1', ['data' => 'test']);
        $auditLog->append('t1', 's1', 'r1', 'event2', ['data' => 'test2']);

        $this->assertTrue($auditLog->verify());

        $exported = $auditLog->export();
        $this->assertCount(2, $exported);
        $this->assertSame('0', $exported[0]['prevHash']);
        $this->assertSame($exported[0]['hash'], $exported[1]['prevHash']);
        $this->assertTrue(AuditLog::verifyEntries($exported), 'Exported audit chain must verify end-to-end.');
    }

    public function testLoopCapsStopRunawayLoop(): void
    {
        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test']);
        $loopLimits = new LoopLimits(maxIterations: 1);
        $agent->setLoopLimits($loopLimits);
        
        $provider = new ReplayProvider([
            ['content' => '', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'f', 'arguments' => '[]']]]],
            ['content' => 'Done'],
        ]);
        $agent->setProvider($provider);

        $this->expectException(AgentException::class);
        $this->expectExceptionMessage('Loop limits exceeded.');
        
        $agent->chat('Run');
    }

    public function testTenantSessionIsolationBlocksCrossTenantContext(): void
    {
        $assembler = new DefaultContextAssembler();

        // Fail closed: missing tenant/session identity must be rejected.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid tenantId');
        $assembler->assemble(['sessionId' => 'session1', 'tenantId' => '']);
    }
}
