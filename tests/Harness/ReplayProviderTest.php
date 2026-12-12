<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Harness\Provider\ReplayProvider;
use PHPUnit\Framework\TestCase;

class ReplayProviderTest extends TestCase
{
    public function testSingleTurnReplay(): void
    {
        $responses = [['content' => 'Hello, world!']];
        $provider = new ReplayProvider($responses);

        $result = $provider->send([['role' => 'user', 'content' => 'Hi']]);

        $this->assertEquals('Hello, world!', $result['content']);
        $this->assertCount(1, $provider->getRequests());
        $this->assertEquals('Hi', $provider->getRequests()[0]['messages'][0]['content']);
    }

    public function testMultiTurnReplay(): void
    {
        $responses = [
            ['content' => 'First'],
            ['content' => 'Second']
        ];
        $provider = new ReplayProvider($responses);

        $provider->send([]);
        $result = $provider->send([]);

        $this->assertEquals('Second', $result['content']);
    }

    public function testStreamReplay(): void
    {
        $responses = [['content' => 'ABC']];
        $provider = new ReplayProvider($responses);

        $tokens = [];
        $result = $provider->stream([], function (string $token) use (&$tokens) {
            $tokens[] = $token;
        });

        $this->assertEquals(['A', 'B', 'C'], $tokens);
        $this->assertEquals('ABC', $result['content']);
    }

    public function testExhaustionThrowsException(): void
    {
        $provider = new ReplayProvider([]);

        $this->expectException(\RuntimeException::class);
        $provider->send([]);
    }
}
