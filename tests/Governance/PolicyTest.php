<?php

declare(strict_types=1);

namespace Tests\Governance;

use NanoAgent\Governance\DefaultPolicy;
use NanoAgent\Governance\PolicyDecision;
use NanoAgent\Governance\PolicyEngine;
use NanoAgent\Governance\PolicyException;
use PHPUnit\Framework\TestCase;

class PolicyTest extends TestCase
{
    public function testDefaultPolicyDenies(): void
    {
        $policy = new DefaultPolicy();
        $decision = $policy->decide('write', []);
        $this->assertInstanceOf(PolicyDecision::class, $decision);
        $this->assertTrue($decision->isDeny());
        $this->assertSame(PolicyDecision::DENY, $decision->effect);
        $this->assertSame('default.deny', $decision->ruleId);
    }

    public function testPolicyEngineAllowsReadByRule(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decision = $engine->decide('read_file', [
            'role' => 'viewer',
            'tool' => 'read_file',
            'args' => ['path' => '/tmp/a.txt'],
            'ctx' => ['env' => 'dev'],
        ]);

        $this->assertTrue($decision->isAllow());
        $this->assertSame('R1', $decision->ruleId);
    }

    public function testPolicyEngineDeniesViewerWriteByRule(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decision = $engine->decide('write_file', [
            'role' => 'viewer',
            'tool' => 'write_file',
            'args' => ['path' => '/docs/a.md'],
            'ctx' => ['env' => 'dev'],
        ]);

        $this->assertTrue($decision->isDeny());
        $this->assertSame('R2', $decision->ruleId);
    }

    public function testPolicyEngineRequiresApprovalForEditorProdDocsWrite(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decision = $engine->decide('write_file', [
            'role' => 'editor',
            'tool' => 'write_file',
            'args' => ['path' => '/docs/a.md'],
            'ctx' => ['env' => 'prod'],
        ]);

        $this->assertTrue($decision->isRequireApproval());
        $this->assertSame('R3', $decision->ruleId);
    }

    public function testPolicyEngineUnclassifiedToolDefaultsToDeny(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decision = $engine->decide('unknown_tool', [
            'role' => 'editor',
            'tool' => 'unknown_tool',
            'args' => [],
            'ctx' => ['env' => 'dev'],
        ]);

        $this->assertTrue($decision->isDeny());
        $this->assertSame('default.unclassified', $decision->ruleId);
    }

    public function testPolicyEngineMissingArgIsFailClosed(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decision = $engine->decide('write_file', [
            'role' => 'editor',
            'tool' => 'write_file',
            'args' => [],
            'ctx' => ['env' => 'dev'],
        ]);

        $this->assertTrue($decision->isDeny());
        $this->assertSame('R5', $decision->ruleId);
    }

    public function testPolicyEngineRejectsInvalidVersion(): void
    {
        $this->expectException(PolicyException::class);
        PolicyEngine::fromArray(['version' => 2, 'rules' => []]);
    }

    public function testPolicyEngineRejectsDuplicateRuleId(): void
    {
        $this->expectException(PolicyException::class);
        PolicyEngine::fromArray([
            'version' => 1,
            'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
            'write_tools' => ['write_file'],
            'read_tools' => ['read_file'],
            'rules' => [
                ['id' => 'R1', 'roles' => ['*'], 'tools' => ['read_file'], 'effect' => 'allow'],
                ['id' => 'R1', 'roles' => ['*'], 'tools' => ['write_file'], 'effect' => 'deny'],
            ],
        ]);
    }

    public function testPolicyDecisionToArrayCarriesRuleId(): void
    {
        $decision = PolicyDecision::requireApproval('R3', 'needs approval', 'call-1', 'write_file');
        $this->assertSame([
            'effect' => 'require-approval',
            'rule_id' => 'R3',
            'reason' => 'needs approval',
            'tool_call_id' => 'call-1',
            'tool' => 'write_file',
        ], $decision->toArray());
    }

    public function testMatchesResolvesDotSegmentsBeforeGlobMatching(): void
    {
        $engine = PolicyEngine::fromArray($this->baseConfig());
        $decide = fn(string $path) => $engine->decide('write_file', [
            'role' => 'editor',
            'tool' => 'write_file',
            'args' => ['path' => $path],
            'ctx' => ['env' => 'dev'],
        ]);

        // A path that only looks like it is under /docs must not get the /docs rule.
        $this->assertSame('R5', $decide('/docs/../etc/passwd')->ruleId);
        $this->assertTrue($decide('/docs/../etc/passwd')->isDeny());
        $this->assertSame('R5', $decide('/docs/..\\..\\etc\\passwd')->ruleId);

        // Real /docs paths, with harmless dot segments, still match.
        $this->assertSame('R4', $decide('/docs/guide.md')->ruleId);
        $this->assertSame('R4', $decide('/docs/./drafts/../guide.md')->ruleId);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseConfig(): array
    {
        return [
            'version' => 1,
            'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
            'write_tools' => ['write_file', 'delete_file', 'send_email', 'shell', 'mcp:*'],
            'read_tools' => ['read_file', 'list_dir'],
            'rules' => [
                ['id' => 'R1', 'roles' => ['viewer', 'editor', 'admin'], 'tools' => ['read_file', 'list_dir'], 'effect' => 'allow'],
                ['id' => 'R2', 'roles' => ['viewer'], 'tools' => ['*'], 'effect' => 'deny', 'reason' => 'viewers never write'],
                ['id' => 'R3', 'roles' => ['editor'], 'tools' => ['write_file'], 'effect' => 'require-approval', 'when' => ['all' => [
                    ['source' => 'ctx.env', 'op' => 'eq', 'value' => 'prod'],
                    ['source' => 'args.path', 'op' => 'matches', 'value' => '/docs/*'],
                ]]],
                ['id' => 'R4', 'roles' => ['editor'], 'tools' => ['write_file'], 'effect' => 'require-approval', 'when' => ['source' => 'args.path', 'op' => 'matches', 'value' => '/docs/*']],
                ['id' => 'R5', 'roles' => ['editor'], 'tools' => ['write_file'], 'effect' => 'deny'],
                ['id' => 'R6', 'roles' => ['admin'], 'tools' => ['delete_file'], 'effect' => 'require-approval', 'when' => ['source' => 'args.recursive', 'op' => 'eq', 'value' => false]],
                ['id' => 'R7', 'roles' => ['admin'], 'tools' => ['delete_file'], 'effect' => 'deny', 'when' => ['source' => 'args.recursive', 'op' => 'exists', 'value' => true]],
                ['id' => 'R8', 'roles' => ['*'], 'tools' => ['send_email'], 'effect' => 'require-approval', 'when' => ['source' => 'args.to', 'op' => 'matches', 'value' => '*@corp.example']],
                ['id' => 'R9', 'roles' => ['*'], 'tools' => ['send_email'], 'effect' => 'deny'],
            ],
        ];
    }
}
