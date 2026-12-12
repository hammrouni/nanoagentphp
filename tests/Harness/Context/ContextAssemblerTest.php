<?php

declare(strict_types=1);

namespace Tests\Harness\Context;

use NanoAgent\Harness\Context\DefaultContextAssembler;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ContextAssemblerTest extends TestCase
{
    public function testAssembleValidatesTenantAndSession(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid tenantId');
        $assembler->assemble(['sessionId' => 's1']);
    }

    public function testAssembleValidatesSessionId(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid sessionId');
        $assembler->assemble(['tenantId' => 't1']);
    }

    public function testAssembleRejectsNonStringTenantId(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing or invalid tenantId');
        $assembler->assemble(['tenantId' => 123, 'sessionId' => 's1']);
    }

    public function testAssembleCreatesContextFromInput(): void
    {
        $assembler = new DefaultContextAssembler();
        $context = $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'runId' => 'r1',
            'userId' => 'u1',
            'budget' => ['tokens' => 50]
        ]);

        $this->assertSame('t1', $context->tenantId);
        $this->assertSame('s1', $context->sessionId);
        $this->assertSame('r1', $context->runId);
        $this->assertSame('u1', $context->userId);
        $this->assertSame(['tokens' => 50], $context->budget);
        $this->assertSame('r1', $context->traceId);
        $this->assertSame([], $context->roles);
        $this->assertSame([], $context->groups);
    }

    public function testAssemblePopulatesRolesGroupsAndTraceId(): void
    {
        $assembler = new DefaultContextAssembler();

        $context = $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'runId' => 'run-1',
            'traceId' => 'trace-9',
            'userId' => 'u1',
            'roles' => ['admin', 'writer'],
            'groups' => ['team-a'],
            'principal' => [
                'role' => 'admin',
                'roles' => ['auditor'],
                'groups' => ['team-b'],
            ],
        ]);

        $this->assertSame('trace-9', $context->traceId);
        $this->assertSame(['admin', 'writer', 'auditor'], $context->roles);
        $this->assertSame(['team-a', 'team-b'], $context->groups);
    }

    public function testAssembleRejectsInvalidRolesType(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid roles: expected string[]');
        $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'roles' => 'admin',
        ]);
    }

    public function testAssembleRejectsInvalidBudgetType(): void
    {
        $assembler = new DefaultContextAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid budget: expected array');
        $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'budget' => '100',
        ]);
    }

    public function testBuildTrimsOldestEligibleMessagesFirst(): void
    {
        $assembler = new DefaultContextAssembler();
        $messages = [
            ['role' => 'system', 'content' => 'System rules'],
            ['role' => 'user', 'content' => 'oldest user message'],
            ['role' => 'assistant', 'content' => 'old assistant reply'],
            ['role' => 'user', 'content' => 'newest user message'],
        ];

        $total = $assembler->estimateMessagesTokens($messages);
        $withoutOldestEligible = $assembler->estimateMessagesTokens([
            $messages[0],
            $messages[2],
            $messages[3],
        ]);

        $trimmed = $assembler->build($messages, $withoutOldestEligible);

        $this->assertLessThan($total, $assembler->estimateMessagesTokens($trimmed));
        $this->assertSame('system', $trimmed[0]['role'] ?? null);
        $this->assertSame('System rules', $trimmed[0]['content'] ?? null);
        $this->assertSame(['old assistant reply', 'newest user message'], array_column(array_slice($trimmed, 1), 'content'));
    }

    public function testBuildPreservesCriticalMessagesAndDeterministicOrder(): void
    {
        $assembler = new DefaultContextAssembler();
        $messages = [
            ['role' => 'system', 'content' => 'S'],
            ['role' => 'user', 'content' => 'first'],
            ['role' => 'assistant', 'content' => 'second', 'metadata' => ['critical' => true]],
            ['role' => 'user', 'content' => 'third'],
            ['role' => 'user', 'content' => 'fourth'],
        ];

        $budget = $assembler->estimateMessagesTokens([$messages[0], $messages[2], $messages[4]]);
        $resultA = $assembler->build($messages, $budget);
        $resultB = $assembler->build($messages, $budget);

        $this->assertSame($resultA, $resultB, 'Identical input and budget must produce identical output.');
        $this->assertSame(['S', 'second', 'fourth'], array_column($resultA, 'content'));
        $this->assertLessThanOrEqual($budget, $assembler->estimateMessagesTokens($resultA));
    }

    public function testBuildEnforcesTokenBudget(): void
    {
        $assembler = new DefaultContextAssembler();
        $messages = [
            ['role' => 'system', 'content' => str_repeat('policy ', 40)],
            ['role' => 'user', 'content' => str_repeat('history ', 80)],
            ['role' => 'assistant', 'content' => str_repeat('reply ', 80)],
            ['role' => 'user', 'content' => 'latest question'],
        ];

        $budget = 80;
        $trimmed = $assembler->build($messages, $budget);

        $this->assertLessThanOrEqual($budget, $assembler->estimateMessagesTokens($trimmed));
        $this->assertNotEmpty($trimmed);
        $this->assertSame('system', $trimmed[0]['role'] ?? null);
    }

    public function testBuildRejectsInvalidBudget(): void
    {
        $assembler = new DefaultContextAssembler();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tokenBudget must be >= 1');
        $assembler->build([['role' => 'user', 'content' => 'hi']], 0);
    }

    public function testAssembleBuildsDeterministicallyTrimmedPromptFromBudget(): void
    {
        $assembler = new DefaultContextAssembler();
        $context = $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'budget' => ['maxTokens' => 40],
            'prompt' => 'System prompt with important rules.',
            'contextData' => [
                'a_old' => str_repeat('old ', 30),
                'b_new' => 'new fact',
            ],
        ]);

        $this->assertIsString($context->contextData['prompt'] ?? null);
        $this->assertLessThanOrEqual(40, $assembler->estimateTokens((string) $context->contextData['prompt']));
        $this->assertSame(40, $context->contextData['token_budget'] ?? null);
    }

    public function testAssembleTrimsMessagesWhenBudgetConfigured(): void
    {
        $assembler = new DefaultContextAssembler();
        $messages = [
            ['role' => 'system', 'content' => 'Rules'],
            ['role' => 'user', 'content' => str_repeat('old ', 40)],
            ['role' => 'user', 'content' => 'new'],
        ];

        $context = $assembler->assemble([
            'tenantId' => 't1',
            'sessionId' => 's1',
            'budget' => ['token_budget' => 20],
            'messages' => $messages,
        ]);

        $assembledMessages = $context->contextData['messages'] ?? null;
        $this->assertIsArray($assembledMessages);
        $this->assertLessThanOrEqual(20, $assembler->estimateMessagesTokens($assembledMessages));
        $this->assertSame('Rules', $assembledMessages[0]['content'] ?? null);
    }
}
