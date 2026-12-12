<?php

declare(strict_types=1);

namespace Tests\Interceptors;

use NanoAgent\Agent;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Interceptors\RateLimitInterceptor;
use NanoAgent\Providers\MockProvider;
use PHPUnit\Framework\TestCase;

class RateLimitInterceptorTest extends TestCase
{
    private float $now = 1000.0;

    /** @var list<float> */
    private array $sleeps = [];

    private function limiter(?int $maxRequests, ?int $maxTokens = null, float $perSeconds = 60.0, float $maxWait = 60.0): RateLimitInterceptor
    {
        return new RateLimitInterceptor(
            maxRequests: $maxRequests,
            maxTokens: $maxTokens,
            perSeconds: $perSeconds,
            maxWaitSeconds: $maxWait,
            clock: fn(): float => $this->now,
            sleep: function (float $s): void {
                $this->sleeps[] = $s;
                $this->now += $s;
            }
        );
    }

    private function agent(RateLimitInterceptor $limiter, int $responses, int $tokens = 0): Agent
    {
        $usage = ['prompt_tokens' => $tokens, 'completion_tokens' => 0, 'total_tokens' => $tokens];
        $agent = new Agent(new MockProvider(array_fill(0, $responses, ['content' => 'ok', 'usage' => $usage])));
        $agent->middleware($limiter);
        return $agent;
    }

    public function testUnderTheLimitNeverWaits(): void
    {
        $limiter = $this->limiter(maxRequests: 3);
        $agent = $this->agent($limiter, 3);

        $agent->chat('1');
        $agent->chat('2');
        $agent->chat('3');

        $this->assertSame([], $this->sleeps);
        $this->assertSame(3, $limiter->getRequestsInWindow());
    }

    public function testRequestLimitWaitsForTheOldestRequestToLeaveTheWindow(): void
    {
        $limiter = $this->limiter(maxRequests: 2, perSeconds: 10);
        $agent = $this->agent($limiter, 3);

        $agent->chat('1');            // t=1000
        $this->now += 4;
        $agent->chat('2');            // t=1004
        $agent->chat('3');            // full: waits until t=1010

        $this->assertCount(1, $this->sleeps);
        $this->assertEqualsWithDelta(6.0, $this->sleeps[0], 0.01);
        $this->assertEqualsWithDelta(6.0, $limiter->getTotalWaitSeconds(), 0.01);
    }

    public function testThrows429WhenTheWaitWouldBeTooLong(): void
    {
        $limiter = $this->limiter(maxRequests: 1, perSeconds: 60, maxWait: 5);
        $agent = $this->agent($limiter, 2);
        $agent->chat('1');

        try {
            $agent->chat('2');
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame(429, $e->getCode());
            $this->assertStringContainsString('Rate limit reached', $e->getMessage());
        }
        $this->assertSame([], $this->sleeps);
    }

    public function testZeroMaxWaitThrowsImmediately(): void
    {
        $limiter = $this->limiter(maxRequests: 1, maxWait: 0);
        $agent = $this->agent($limiter, 2);
        $agent->chat('1');

        $this->expectException(ProviderException::class);
        $agent->chat('2');
    }

    public function testTokenLimitCountsReportedUsage(): void
    {
        $limiter = $this->limiter(maxRequests: null, maxTokens: 1000, perSeconds: 60);
        $agent = $this->agent($limiter, 3, tokens: 600);

        $agent->chat('1');            // 600 tokens at t=1000
        $this->now += 10;
        $agent->chat('2');            // 600 < 1000: no wait; now 1200 at t=1010
        $this->assertSame([], $this->sleeps);
        $this->assertSame(1200, $limiter->getTokensInWindow());

        // 1200 >= 1000: the first entry must expire (t=1060), leaving 600.
        $agent->chat('3');
        $this->assertCount(1, $this->sleeps);
        $this->assertEqualsWithDelta(50.0, $this->sleeps[0], 0.01);
    }

    public function testWindowSlides(): void
    {
        $limiter = $this->limiter(maxRequests: 1, perSeconds: 10);
        $agent = $this->agent($limiter, 2);

        $agent->chat('1');
        $this->now += 11;
        $agent->chat('2');

        $this->assertSame([], $this->sleeps);
        $this->assertSame(1, $limiter->getRequestsInWindow());
    }

    public function testStreamIsLimitedToo(): void
    {
        $limiter = $this->limiter(maxRequests: 1, maxWait: 0);
        $agent = $this->agent($limiter, 2);
        $agent->stream('1', fn() => null);

        $this->expectException(ProviderException::class);
        $agent->stream('2', fn() => null);
    }

    /**
     * @dataProvider invalidArguments
     */
    public function testRejectsInvalidArguments(callable $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    public static function invalidArguments(): array
    {
        return [
            'no limit' => [fn() => new RateLimitInterceptor()],
            'zero requests' => [fn() => new RateLimitInterceptor(maxRequests: 0)],
            'zero tokens' => [fn() => new RateLimitInterceptor(maxTokens: 0)],
            'zero window' => [fn() => new RateLimitInterceptor(maxRequests: 1, perSeconds: 0.0)],
            'negative wait' => [fn() => new RateLimitInterceptor(maxRequests: 1, maxWaitSeconds: -1.0)],
        ];
    }
}
