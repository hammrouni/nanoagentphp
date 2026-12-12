<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Agent;
use NanoAgent\Providers\MockProvider;
use PHPUnit\Framework\TestCase;

class BackwardCompatibilityTest extends TestCase
{
    public function testAgentPublicApiRemainsUnchanged()
    {
        $agent = new Agent(['provider' => 'mock', 'api_key' => 'test', 'model' => 'gpt-4'], 'You are a bot');
        $this->assertEquals('gpt-4', $agent->getLlmConfig()['model']);
        $this->assertEquals(10, $agent->getMaxIterations());
    }

    public function testDefaultExampleRunsUnchanged()
    {
        $agent = new Agent(new MockProvider([['content' => 'ok']]));
        $this->assertEquals('ok', $agent->chat('Hi'));
    }
}
