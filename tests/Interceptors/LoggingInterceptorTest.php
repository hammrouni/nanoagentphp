<?php

declare(strict_types=1);

namespace Tests\Interceptors;

use NanoAgent\Agent;
use NanoAgent\Contracts\Provider;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Interceptors\LoggingInterceptor;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Tools\FunctionTool;
use PHPUnit\Framework\TestCase;

class LoggingInterceptorTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $records = [];

    private function logger(): callable
    {
        return function (string $level, string $message, array $context): void {
            $this->records[] = [$level, $message, $context];
        };
    }

    public function testLogsCompletedCallWithoutContentByDefault(): void
    {
        $agent = new Agent(new MockProvider([[
            'content' => 'secret answer',
            'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10, 'total_tokens' => 60],
        ]]), 'system');
        $agent->middleware(new LoggingInterceptor($this->logger()));
        $agent->chat('secret question');

        $this->assertCount(1, $this->records);
        [$level, $message, $context] = $this->records[0];
        $this->assertSame('info', $level);
        $this->assertStringContainsString('60 tokens', $message);
        $this->assertSame('send', $context['mode']);
        $this->assertSame(2, $context['messages']);
        $this->assertSame(60, $context['total_tokens']);
        $this->assertFalse($context['cached']);
        $this->assertIsInt($context['duration_ms']);
        $this->assertStringNotContainsString('secret', json_encode($this->records));
    }

    public function testLogContentIncludesTruncatedText(): void
    {
        $agent = new Agent(new MockProvider([['content' => str_repeat('a', 50)]]));
        $agent->middleware(new LoggingInterceptor($this->logger(), logContent: true, maxContentLength: 10));
        $agent->chat('héllo wörld, long question');

        $context = $this->records[0][2];
        $this->assertSame('aaaaaaaaaa…', $context['content']);
        $this->assertSame(1, preg_match('//u', $context['last_message']), 'cut must stay valid UTF-8');
        $this->assertStringStartsWith('héllo w', $context['last_message']);
    }

    public function testErrorsAreLoggedAndRethrown(): void
    {
        $failing = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                throw new ProviderException('503 down', 503);
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                throw new ProviderException('503 down', 503);
            }
        };
        $agent = new Agent($failing);
        $agent->middleware(new LoggingInterceptor($this->logger()));

        try {
            $agent->stream('hi', fn() => null);
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame('503 down', $e->getMessage());
        }

        [$level, $message, $context] = $this->records[0];
        $this->assertSame('error', $level);
        $this->assertStringContainsString('503 down', $message);
        $this->assertSame('stream', $context['mode']);
        $this->assertSame(ProviderException::class, $context['exception']);
        $this->assertSame(503, $context['code']);
    }

    public function testToolBatchesAreLogged(): void
    {
        $tool = new FunctionTool('lookup', 'Look up', ['type' => 'object', 'properties' => []], fn() => 'found');
        $agent = new Agent(new MockProvider([
            ['content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"id":7}']]]],
            ['content' => 'done'],
        ]), '', [$tool]);
        $agent->middleware(new LoggingInterceptor($this->logger()));
        $agent->chat('find 7');

        $messages = array_column($this->records, 1);
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('tools requested: lookup', $messages[0]);
        $this->assertStringContainsString('Ran 1 tool call(s) [lookup]', $messages[1]);
        $this->assertArrayNotHasKey('arguments', $this->records[1][2]);
    }

    public function testAcceptsPsr3StyleLogger(): void
    {
        $logger = new class {
            public array $lines = [];
            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = "$level: $message";
            }
        };
        $agent = new Agent(new MockProvider([['content' => 'ok']]));
        $agent->middleware(new LoggingInterceptor($logger));
        $agent->chat('hi');

        $this->assertCount(1, $logger->lines);
        $this->assertStringStartsWith('info: LLM send ok', $logger->lines[0]);
    }

    public function testRejectsInvalidLogger(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LoggingInterceptor('not a logger');
    }
}
