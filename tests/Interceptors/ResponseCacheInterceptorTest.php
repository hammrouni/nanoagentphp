<?php

declare(strict_types=1);

namespace Tests\Interceptors;

use NanoAgent\Agent;
use NanoAgent\Interceptors\ArrayResponseCache;
use NanoAgent\Interceptors\BudgetStopInterceptor;
use NanoAgent\Interceptors\ResponseCacheInterceptor;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Tools\FunctionTool;
use PHPUnit\Framework\TestCase;

class ResponseCacheInterceptorTest extends TestCase
{
    private const USAGE = ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120];

    /** Same system prompt + same question => same messages => same key. */
    private function ask(ResponseCacheInterceptor $cache, MockProvider $provider, string $question): string
    {
        $agent = new Agent($provider, 'You are terse.');
        $agent->middleware($cache);
        return $agent->chat($question);
    }

    public function testIdenticalRequestIsServedFromCache(): void
    {
        $provider = new MockProvider([
            ['content' => 'Paris', 'usage' => self::USAGE],
            ['content' => 'should not be used'],
        ]);
        $cache = new ResponseCacheInterceptor();

        $this->assertSame('Paris', $this->ask($cache, $provider, 'Capital of France?'));
        $this->assertSame('Paris', $this->ask($cache, $provider, 'Capital of France?'));

        $this->assertCount(1, $provider->getCapturedRequests());
        $this->assertSame(1, $cache->getHits());
        $this->assertSame(1, $cache->getMisses());
    }

    public function testCacheHitCostsNothing(): void
    {
        $provider = new MockProvider([['content' => 'Paris', 'usage' => self::USAGE]]);
        $cache = new ResponseCacheInterceptor();
        $budget = new BudgetStopInterceptor(maxTokens: 1000);

        $agent = new Agent($provider, 'You are terse.');
        $agent->middleware($cache, $budget);
        $agent->chat('Capital of France?');
        $agent->clearHistory();
        $agent->chat('Capital of France?');

        $this->assertSame(120, $agent->usage()->totalTokens);
        $this->assertSame(120, $budget->getTotalTokensUsed());
    }

    public function testDifferentRequestsMiss(): void
    {
        $provider = new MockProvider([['content' => 'Paris'], ['content' => 'Berlin']]);
        $cache = new ResponseCacheInterceptor();

        $this->assertSame('Paris', $this->ask($cache, $provider, 'Capital of France?'));
        $this->assertSame('Berlin', $this->ask($cache, $provider, 'Capital of Germany?'));
        $this->assertSame(0, $cache->getHits());
    }

    public function testTtlExpires(): void
    {
        $now = 0.0;
        $store = new ArrayResponseCache(function () use (&$now): float {
            return $now;
        });
        $provider = new MockProvider([['content' => 'v1'], ['content' => 'v2']]);
        $cache = new ResponseCacheInterceptor($store, ttlSeconds: 60);

        $this->assertSame('v1', $this->ask($cache, $provider, 'q'));
        $now = 59.0;
        $this->assertSame('v1', $this->ask($cache, $provider, 'q'));
        $now = 61.0;
        $this->assertSame('v2', $this->ask($cache, $provider, 'q'));
    }

    public function testToolCallResponsesCanBeExcluded(): void
    {
        $toolCall = [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'now', 'arguments' => '{}']]];
        $provider = new MockProvider([
            ['content' => '', 'tool_calls' => $toolCall],
            ['content' => 'It is noon'],
            ['content' => '', 'tool_calls' => $toolCall],
            ['content' => 'It is noon'],
        ]);
        $tool = new FunctionTool('now', 'Current time', ['type' => 'object', 'properties' => []], fn() => 'noon');
        $cache = new ResponseCacheInterceptor(cacheToolCalls: false);

        foreach ([1, 2] as $_) {
            $agent = new Agent($provider, 'You are terse.', [$tool]);
            $agent->middleware($cache);
            $this->assertSame('It is noon', $agent->chat('Time?'));
        }

        // The tool-call step is never cached; the final answer (same tool result) is.
        $this->assertCount(3, $provider->getCapturedRequests());
        $this->assertSame(1, $cache->getHits());
    }

    public function testEmptyAnswersAreNotCached(): void
    {
        $provider = new MockProvider([['content' => ''], ['content' => 'real answer']]);
        $cache = new ResponseCacheInterceptor();

        $this->assertSame('', $this->ask($cache, $provider, 'q'));
        $this->assertSame('real answer', $this->ask($cache, $provider, 'q'));
    }

    public function testStreamHitReplaysTextToCallback(): void
    {
        $provider = new MockProvider([['content' => 'Paris']]);
        $cache = new ResponseCacheInterceptor();

        foreach ([1, 2] as $_) {
            $agent = new Agent($provider, 'You are terse.');
            $agent->middleware($cache);
            $tokens = '';
            $agent->stream('Capital of France?', function (string $t) use (&$tokens): void {
                $tokens .= $t;
            });
            $this->assertSame('Paris', $tokens);
        }
        $this->assertSame(1, $cache->getHits());
    }

    public function testAcceptsAnyPsr16StyleStore(): void
    {
        $store = new class {
            public array $data = [];
            public array $ttls = [];
            public function get($key, $default = null)
            {
                return $this->data[$key] ?? $default;
            }
            public function set($key, $value, $ttl = null): bool
            {
                $this->data[$key] = $value;
                $this->ttls[$key] = $ttl;
                return true;
            }
        };
        $cache = new ResponseCacheInterceptor($store, ttlSeconds: 300, keyPrefix: 'gpt4o.');
        $this->ask($cache, new MockProvider([['content' => 'Paris', 'usage' => self::USAGE]]), 'q');

        $this->assertCount(1, $store->data);
        $key = array_key_first($store->data);
        $this->assertMatchesRegularExpression('/^gpt4o\.[0-9a-f]{64}$/', $key);
        $this->assertSame(300, $store->ttls[$key]);
        $this->assertArrayNotHasKey('usage', $store->data[$key], 'usage is not stored');
    }

    public function testRejectsStoreWithoutGetSet(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ResponseCacheInterceptor(new \stdClass());
    }

    public function testRejectsUnsafeKeyPrefix(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ResponseCacheInterceptor(keyPrefix: 'bad:prefix');
    }

    public function testRejectsNonPositiveTtl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ResponseCacheInterceptor(ttlSeconds: 0);
    }
}
