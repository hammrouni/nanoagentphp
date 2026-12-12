<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Agent;
use NanoAgent\Harness\Context\LoopLimits;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Contracts\Tool;
use PHPUnit\Framework\TestCase;

class LoopLimitsTest extends TestCase
{
    public function testMaxIterationsLimit()
    {
        $agent = new Agent(new MockProvider([
            ['content' => 'First', 'tool_calls' => []],
        ]));
        
        // This should pass
        $agent->setLoopLimits(new LoopLimits(maxIterations: 1));
        $this->assertEquals('First', $agent->chat('Hi'));

        // This should fail
        $agent = new Agent(new MockProvider([
            ['content' => 'First', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'f', 'arguments' => '[]']]]],
            ['content' => 'Second', 'tool_calls' => []],
        ]));
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'f'; }
            public function toArray(): array { return ['name' => 'f']; }
            public function execute(array $args): mixed { return 'ok'; }
        });
        $agent->setLoopLimits(new LoopLimits(maxIterations: 1));
        
        $this->expectException(\NanoAgent\Exceptions\AgentException::class);
        $agent->chat('Hi');
    }

    public function testMaxToolCallsLimit()
    {
        $agent = new Agent(new MockProvider([
            ['content' => 'Call 1', 'tool_calls' => [['id' => '1', 'function' => ['name' => 'f', 'arguments' => '[]']]]],
            ['content' => 'Call 2', 'tool_calls' => [['id' => '2', 'function' => ['name' => 'f', 'arguments' => '[]']]]],
        ]));
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'f'; }
            public function toArray(): array { return ['name' => 'f']; }
            public function execute(array $args): mixed { return 'ok'; }
        });
        
        $agent->setLoopLimits(new LoopLimits(maxToolCalls: 1));
        
        $this->expectException(\NanoAgent\Exceptions\AgentException::class);
        $this->expectExceptionMessage("Loop limits exceeded.");
        $agent->chat('Hi');
    }

    public function testDeadlineTimeoutStopsLoop(): void
    {
        $agent = new Agent(new MockProvider([
            ['content' => 'late', 'tool_calls' => []],
        ]));

        $agent->setLoopLimits(new LoopLimits(maxIterations: 10, maxProviderCalls: 10, maxToolCalls: 10, deadline: microtime(true) - 1));

        $this->expectException(\NanoAgent\Exceptions\AgentException::class);
        $this->expectExceptionMessage('Loop limits exceeded.');
        $agent->chat('Hi');
    }

    public function testLoopLimitsIsExpiredByDeadline(): void
    {
        $limits = new LoopLimits(deadline: microtime(true) - 0.001);
        $this->assertTrue($limits->isExpired(0, 0, 0));

        $future = new LoopLimits(deadline: microtime(true) + 60);
        $this->assertFalse($future->isExpired(0, 0, 0));
    }
}
