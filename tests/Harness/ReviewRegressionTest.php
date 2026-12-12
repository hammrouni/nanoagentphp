<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Agent;
use NanoAgent\Governance\ApprovalService;
use NanoAgent\Governance\Policy;
use NanoAgent\Governance\PolicyDecision;
use NanoAgent\Memory\ArrayMemory;
use NanoAgent\Memory\TenantScopedMemory;
use NanoAgent\Providers\MockProvider;
use NanoAgent\StreamEvent;
use NanoAgent\Tools\FunctionTool;
use PHPUnit\Framework\TestCase;

/**
 * Regressions for issues found while reviewing the harness/governance work.
 */
class ReviewRegressionTest extends TestCase
{
    public function testSwitchingTenantRescopesMemoryAndReloadsHistory(): void
    {
        $shared = new ArrayMemory();
        (new TenantScopedMemory($shared, 'tenant-b'))->save('s1', [['role' => 'user', 'content' => 'B data']]);

        $agent = new Agent(new MockProvider([['content' => 'ok']]));
        $agent->setRunContext('tenant-a', 's1');
        $agent->setMemory($shared, 's1');
        $this->assertSame([], $agent->getHistory());

        // Moving the agent to tenant B must scope storage to B, not keep A's wrapper.
        $agent->setRunContext('tenant-b', 's1');
        $memory = $agent->getMemory();
        $this->assertInstanceOf(TenantScopedMemory::class, $memory);
        $this->assertSame('tenant-b', $memory->getTenantId());
        $this->assertSame('B data', $agent->getHistory()[0]['content']);
    }

    public function testRunContextAfterMemoryReloadsFromScopedKey(): void
    {
        $shared = new ArrayMemory();
        $shared->save('s1', [['role' => 'user', 'content' => 'unscoped legacy']]);

        $agent = new Agent(new MockProvider([['content' => 'ok']]));
        $agent->setMemory($shared, 's1');
        $this->assertCount(1, $agent->getHistory());

        $agent->setRunContext('tenant-x', 's1');
        $this->assertSame([], $agent->getHistory(), 'History must come from the tenant-scoped key.');
        $this->assertSame('unscoped legacy', $shared->load('s1')[0]['content'], 'Unscoped data must be untouched.');
    }

    public function testStreamSseMatchesToolResultsByIdWhenPolicyDeniesFirstCall(): void
    {
        $provider = new MockProvider([
            [
                'content' => '',
                'tool_calls' => [
                    ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'allowed_tool', 'arguments' => '{}']],
                    ['id' => 'c2', 'type' => 'function', 'function' => ['name' => 'denied_tool', 'arguments' => '{}']],
                ],
            ],
            ['content' => 'done'],
        ]);

        $agent = new Agent($provider);
        $agent->registerTool(new FunctionTool('allowed_tool', 'ok', [], fn() => 'ALLOWED-OUTPUT'));
        $agent->registerTool(new FunctionTool('denied_tool', 'no', [], fn() => 'SHOULD-NOT-RUN'));

        $policy = new class implements Policy {
            public function decide(string $action, array $context): PolicyDecision
            {
                return $action === 'denied_tool'
                    ? PolicyDecision::deny('test.deny', 'nope')
                    : PolicyDecision::allow('test.allow');
            }
        };
        $agent->setGovernance($policy, new ApprovalService(fn() => false));

        $ends = [];
        foreach ($agent->streamSSE('go') as $event) {
            $data = $event->toArray();
            if ($event->type === StreamEvent::TYPE_TOOL && $data['phase'] === StreamEvent::PHASE_END) {
                $ends[$data['id']] = $data['result'];
            }
        }

        $this->assertSame('ALLOWED-OUTPUT', $ends['c1']);
        $this->assertStringContainsString('tool_denied', $ends['c2']);
    }

    public function testPolicyKeepsToolResultsInCallOrderAndDecidesBeforeRunning(): void
    {
        $events = [];
        $call = fn(string $id, string $name) => ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']];
        $provider = new MockProvider([
            ['content' => '', 'tool_calls' => [$call('c1', 'ok'), $call('c2', 'blocked'), $call('c3', 'ok'), $call('c4', 'ask')]],
            ['content' => 'done'],
        ]);

        $agent = new Agent($provider);
        $agent->registerTool(new FunctionTool('ok', 'ok', [], function () use (&$events) {
            $events[] = 'run ok';
            return 'OK';
        }));
        $agent->registerTool(new FunctionTool('blocked', 'no', [], fn() => 'SHOULD-NOT-RUN'));
        $agent->registerTool(new FunctionTool('ask', 'approval', [], function () use (&$events) {
            $events[] = 'run ask';
            return 'ASKED';
        }));

        $policy = new class implements Policy {
            public function decide(string $action, array $context): PolicyDecision
            {
                if ($action === 'blocked') {
                    return PolicyDecision::deny('test.deny', 'nope');
                }
                return $action === 'ask'
                    ? PolicyDecision::requireApproval('test.ask')
                    : PolicyDecision::allow('test.allow');
            }
        };
        $agent->setGovernance($policy, new ApprovalService(function () use (&$events) {
            $events[] = 'approval';
            return true;
        }));

        $agent->chat('go');

        $results = array_values(array_filter($agent->getHistory(), fn($m) => $m['role'] === 'tool'));
        $this->assertSame(['c1', 'c2', 'c3', 'c4'], array_column($results, 'tool_call_id'));
        $this->assertStringContainsString('tool_denied', $results[1]['content']);
        $this->assertSame('ASKED', $results[3]['content']);
        $this->assertSame(['approval', 'run ok', 'run ok', 'run ask'], $events, 'Approvals are asked before any tool runs.');
    }
}
