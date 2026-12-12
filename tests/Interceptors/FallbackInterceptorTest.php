<?php

declare(strict_types=1);

namespace Tests\Interceptors;

use NanoAgent\Agent;
use NanoAgent\Contracts\Provider;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Interceptors\FallbackInterceptor;
use NanoAgent\Interceptors\PiiScrubInterceptor;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Usage\RateTable;
use PHPUnit\Framework\TestCase;

class FallbackInterceptorTest extends TestCase
{
    /** A provider that always throws the given exception and counts calls. */
    private function failing(\Throwable $error): Provider
    {
        return new class($error) implements Provider {
            public int $calls = 0;
            public function __construct(private \Throwable $error) {}
            public function send(array $messages, array $tools = []): array
            {
                $this->calls++;
                throw $this->error;
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                $this->calls++;
                throw $this->error;
            }
        };
    }

    /** A MockProvider that reports a model, like the built-in providers do. */
    private function modelProvider(string $model, array $responses): MockProvider
    {
        return new class($model, $responses) extends MockProvider {
            public function __construct(public string $model, array $responses)
            {
                parent::__construct($responses);
            }
        };
    }

    public function testPrimarySuccessDoesNotCallFallback(): void
    {
        $backup = new MockProvider([['content' => 'backup']]);
        $fallback = new FallbackInterceptor([$backup]);
        $agent = new Agent(new MockProvider([['content' => 'primary']]));
        $agent->middleware($fallback);

        $this->assertSame('primary', $agent->chat('hi'));
        $this->assertSame([], $backup->getCapturedRequests());
        $this->assertSame(0, $fallback->getFallbackCount());
        $this->assertSame('primary', $fallback->getLastServedBy());
    }

    public function testProviderExceptionSwitchesToFallback(): void
    {
        $primary = $this->failing(new ProviderException('503 down', 503));
        $backup = new MockProvider([['content' => 'from backup']]);
        $fallback = new FallbackInterceptor([$backup]);
        $agent = new Agent($primary);
        $agent->middleware($fallback);

        $this->assertSame('from backup', $agent->chat('hi'));
        $this->assertSame(1, $primary->calls);
        $this->assertCount(1, $backup->getCapturedRequests());
        $this->assertSame(1, $fallback->getFallbackCount());
        $this->assertSame('MockProvider', $fallback->getLastServedBy());
    }

    public function testFallbacksAreTriedInOrder(): void
    {
        $second = $this->failing(new ProviderException('429', 429));
        $third = new MockProvider([['content' => 'third answered']]);
        $agent = new Agent($this->failing(new ProviderException('500', 500)));
        $agent->middleware(new FallbackInterceptor([$second, $third]));

        $this->assertSame('third answered', $agent->chat('hi'));
        $this->assertSame(1, $second->calls);
    }

    public function testFallbackResponseIsPricedAtTheFallbackModel(): void
    {
        $usage = ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000];
        $backup = $this->modelProvider('gpt-4o-mini', [['content' => 'cheap', 'usage' => $usage]]);
        $primary = $this->failing(new ProviderException('down', 503));

        $agent = new Agent($primary);
        $agent->middleware(new FallbackInterceptor([$backup]));
        $agent->enableActivityLogging();
        $agent->chat('hi');

        $expected = (new RateTable())->estimateCost('gpt-4o-mini', 1000, 1000);
        $this->assertEqualsWithDelta($expected, $agent->usage()->estimatedCost, 1e-12);
        $this->assertStringContainsString('gpt-4o-mini', implode("\n", $agent->getActivityLog()));
    }

    public function testOtherExceptionsPropagateWithoutFallback(): void
    {
        $backup = new MockProvider([['content' => 'backup']]);
        $agent = new Agent($this->failing(new \LogicException('bug')));
        $agent->middleware(new FallbackInterceptor([$backup]));

        try {
            $agent->chat('hi');
            $this->fail('Expected LogicException');
        } catch (\LogicException $e) {
            $this->assertSame('bug', $e->getMessage());
        }
        $this->assertSame([], $backup->getCapturedRequests());
    }

    public function testCustomShouldFallback(): void
    {
        $backup = new MockProvider([['content' => 'backup']]);
        $only5xx = static fn(\Throwable $e): bool => $e instanceof ProviderException && $e->getCode() >= 500;
        $agent = new Agent($this->failing(new ProviderException('bad request', 400)));
        $agent->middleware(new FallbackInterceptor([$backup], $only5xx));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('bad request');
        $agent->chat('hi');
    }

    public function testAllProvidersFailingThrowsCombinedError(): void
    {
        $last = new ProviderException('backup timeout', 0);
        $agent = new Agent($this->failing(new ProviderException('primary 503', 503)));
        $agent->middleware(new FallbackInterceptor([$this->failing($last)]));

        try {
            $agent->chat('hi');
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('primary 503', $e->getMessage());
            $this->assertStringContainsString('backup timeout', $e->getMessage());
            $this->assertSame($last, $e->getPrevious());
        }
    }

    public function testStreamFallbackUsesSameTokenCallback(): void
    {
        $agent = new Agent($this->failing(new ProviderException('down', 503)));
        $agent->middleware(new FallbackInterceptor([new MockProvider([['content' => 'streamed by backup']])]));

        $tokens = '';
        $result = $agent->stream('hi', function (string $t) use (&$tokens): void {
            $tokens .= $t;
        });

        $this->assertSame('streamed by backup', $result);
        $this->assertSame('streamed by backup', $tokens);
    }

    public function testScrubberRegisteredBeforeFallbackAlsoProtectsFallback(): void
    {
        $backup = new MockProvider([['content' => 'ok']]);
        $agent = new Agent($this->failing(new ProviderException('down', 503)));
        $agent->middleware(
            new PiiScrubInterceptor(['/\d{3}-\d{2}-\d{4}/' => '[SSN]']),
            new FallbackInterceptor([$backup])
        );
        $agent->chat('My SSN is 123-45-6789');

        $sent = $backup->getCapturedRequests()[0]['messages'];
        $this->assertSame('My SSN is [SSN]', end($sent)['content']);
    }

    public function testRejectsEmptyOrInvalidFallbacks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FallbackInterceptor([]);
    }

    public function testRejectsNonProviderFallback(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FallbackInterceptor([new \stdClass()]);
    }
}
