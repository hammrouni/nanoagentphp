<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Agent;
use NanoAgent\Harness\Context\DefaultContextAssembler;
use NanoAgent\Memory\ArrayMemory;
use NanoAgent\Memory\TenantScopedMemory;
use NanoAgent\Providers\MockProvider;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;

class TenantSessionIsolationTest extends TestCase
{
    public function testContextAssemblyRequiresTenantAndSession(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $assembler->assemble([]);
    }

    public function testContextAssemblyRejectsInvalidSession(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid sessionId');
        $assembler->assemble(['tenantId' => 't1', 'sessionId' => '']);
    }

    public function testTenantScopedMemoryIsolatesReadsAndWrites(): void
    {
        $shared = new ArrayMemory();
        $tenantA = new TenantScopedMemory($shared, 'tenant-a');
        $tenantB = new TenantScopedMemory($shared, 'tenant-b');

        $tenantA->save('session-1', [['role' => 'user', 'content' => 'A']]);
        $tenantB->save('session-1', [['role' => 'user', 'content' => 'B']]);

        $this->assertSame('A', $tenantA->load('session-1')[0]['content']);
        $this->assertSame('B', $tenantB->load('session-1')[0]['content']);

        $tenantA->clear('session-1');
        $this->assertSame([], $tenantA->load('session-1'));
        $this->assertSame('B', $tenantB->load('session-1')[0]['content'], 'Clearing tenant A must not affect tenant B.');
    }

    public function testTenantScopedMemoryRejectsEmptyTenant(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a non-empty tenantId');
        new TenantScopedMemory(new ArrayMemory(), '');
    }

    public function testTenantScopedMemoryRejectsEmptySession(): void
    {
        $memory = new TenantScopedMemory(new ArrayMemory(), 'tenant-a');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a non-empty sessionId');
        $memory->load('');
    }

    public function testAgentSetRunContextWrapsMemoryAndIsolatesTenants(): void
    {
        $shared = new ArrayMemory();

        $agentA = new Agent(new MockProvider([['content' => 'ok-a']]));
        $agentA->setRunContext('tenant-a', 'session-1', 'run-a', 'trace-a');
        $agentA->setMemory($shared, 'session-1');
        $agentA->chat('hello from A');

        $agentB = new Agent(new MockProvider([['content' => 'ok-b']]));
        $agentB->setRunContext('tenant-b', 'session-1', 'run-b', 'trace-b');
        $agentB->setMemory($shared, 'session-1');

        $this->assertSame([], $agentB->getHistory(), 'Tenant B must not see tenant A history for same session id.');
        $agentB->chat('hello from B');

        $agentA2 = new Agent(new MockProvider([['content' => 'follow-up']]));
        $agentA2->setRunContext('tenant-a', 'session-1', 'run-a2', 'trace-a2');
        $agentA2->setMemory($shared, 'session-1');
        $this->assertCount(2, $agentA2->getHistory());
        $this->assertSame('hello from A', $agentA2->getHistory()[0]['content']);
        $this->assertSame('ok-a', $agentA2->getHistory()[1]['content']);
    }

    public function testAgentSetMemoryBeforeRunContextWrapsExistingMemory(): void
    {
        $shared = new ArrayMemory();
        $agent = new Agent(new MockProvider([]));
        $agent->setMemory($shared, 'session-1');
        $agent->setRunContext('tenant-x', 'session-1');

        $this->assertInstanceOf(TenantScopedMemory::class, $agent->getMemory());
    }
}
