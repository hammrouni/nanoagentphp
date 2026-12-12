<?php

declare(strict_types=1);

namespace Tests\Harness\Context;

use NanoAgent\Harness\Context\RunContext;
use PHPUnit\Framework\TestCase;

class RunContextTest extends TestCase
{
    public function testRunContextIsImmutable(): void
    {
        $context = new RunContext(
            tenantId: 't1',
            sessionId: 's1',
            runId: 'r1',
            userId: 'u1',
            budget: ['tokens' => 100]
        );

        $this->assertSame('t1', $context->tenantId);
        $this->assertSame('s1', $context->sessionId);
        $this->assertSame('r1', $context->runId);
        $this->assertSame('u1', $context->userId);
        $this->assertSame(['tokens' => 100], $context->budget);
    }

    public function testRunContextExposesPrincipalRolesGroupsAndTraceId(): void
    {
        $context = new RunContext(
            tenantId: 'tenant-a',
            sessionId: 'session-a',
            runId: 'run-1',
            userId: 'user-1',
            budget: ['tokens' => 10],
            deadline: null,
            contextData: ['channel' => 'cli'],
            traceId: 'trace-123',
            roles: ['admin', 'operator'],
            groups: ['ops', 'eu']
        );

        $this->assertSame('trace-123', $context->traceId);
        $this->assertSame(['admin', 'operator'], $context->roles);
        $this->assertSame(['ops', 'eu'], $context->groups);
        $this->assertSame(['admin', 'operator'], $context->principalRoles());
        $this->assertSame(['ops', 'eu'], $context->principalGroups());
    }

    public function testRunContextDefaultsTraceIdRolesGroupsForCompatibility(): void
    {
        $context = new RunContext(
            tenantId: 't1',
            sessionId: 's1',
            runId: 'r1',
            userId: 'u1',
            budget: []
        );

        $this->assertSame('', $context->traceId);
        $this->assertSame([], $context->roles);
        $this->assertSame([], $context->groups);
    }
}
