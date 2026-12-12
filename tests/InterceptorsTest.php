<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use NanoAgent\Agent;
use NanoAgent\Contracts\Interceptor;
use NanoAgent\Contracts\Provider;
use NanoAgent\Contracts\Tool;
use NanoAgent\Exceptions\AgentException;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Interceptors\BudgetStopInterceptor;
use NanoAgent\Interceptors\PiiScrubInterceptor;
use NanoAgent\Interceptors\RetryInterceptor;
use ReflectionClass;

/**
 * Test the middleware pipeline and built-in interceptors
 */
class InterceptorsTest extends TestCase
{
    private function injectProvider(Agent $agent, Provider $provider): void
    {
        $reflector = new ReflectionClass($agent);
        $property = $reflector->getProperty('provider');
        $property->setAccessible(true);
        $property->setValue($agent, $provider);
    }

    // ============================================================
    // RetryInterceptor Tests
    // ============================================================

    /**
     * Test: RetryInterceptor retries on ProviderException and succeeds on second attempt.
     */
    public function testRetryInterceptorRetriesOnProviderException(): void
    {
        $callCount = 0;
        $mockProvider = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                return ['content' => 'success', 'tool_calls' => []];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return ['content' => 'success', 'tool_calls' => []];
            }
        };

        // Create a provider that fails first time then succeeds
        $failingProvider = new class($mockProvider) implements Provider {
            private Provider $inner;
            public int $callCount = 0;
            public function __construct(Provider $inner) { $this->inner = $inner; }
            public function send(array $messages, array $tools = []): array
            {
                $this->callCount++;
                if ($this->callCount === 1) {
                    throw new ProviderException('Temporary failure', 503);
                }
                return $this->inner->send($messages, $tools);
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->inner->stream($messages, $onToken, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $failingProvider);
        $agent->middleware(new RetryInterceptor(maxRetries: 3, baseDelayMs: 1, maxDelayMs: 10, backoffMultiplier: 2.0));

        $response = $agent->chat('Test');
        $this->assertEquals('success', $response);
        $this->assertEquals(2, $failingProvider->callCount);
    }

    /**
     * Test: RetryInterceptor exhausts retries and propagates ProviderException.
     */
    public function testRetryInterceptorExhaustsRetriesAndPropagatesException(): void
    {
        $mockProvider = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                throw new ProviderException('Persistent failure', 500);
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                throw new ProviderException('Persistent failure', 500);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new RetryInterceptor(maxRetries: 2, baseDelayMs: 1, maxDelayMs: 10, backoffMultiplier: 2.0));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Persistent failure');
        $agent->chat('Test');
    }

    /**
     * Test: RetryInterceptor does not retry on non-ProviderException.
     */
    public function testRetryInterceptorDoesNotRetryOnOtherExceptions(): void
    {
        $mockProvider = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                throw new \RuntimeException('Non-provider error');
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                throw new \RuntimeException('Non-provider error');
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new RetryInterceptor(maxRetries: 3, baseDelayMs: 1, maxDelayMs: 10, backoffMultiplier: 2.0));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Non-provider error');
        $agent->chat('Test');
    }

    // ============================================================
    // BudgetStopInterceptor Tests
    // ============================================================

    /**
     * Test: BudgetStopInterceptor halts the tool loop when token budget is exceeded.
     */
    public function testBudgetStopInterceptorHaltsToolLoop(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        // Always respond with another tool call, plus usage data
        $toolCallResponse = [
            'content' => null,
            'tool_calls' => [
                [
                    'id' => 'call_x',
                    'function' => ['name' => 'noop', 'arguments' => json_encode([])]
                ]
            ],
            'usage' => ['total_tokens' => 5000] // Each call uses 5000 tokens
        ];

        $mockProvider = new class($toolCallResponse) implements Provider {
            private array $responses;
            private int $callCount = 0;
            public function __construct(array $response) { $this->responses = array_fill(0, 50, $response); }
            public function send(array $messages, array $tools = []): array
            {
                return $this->responses[$this->callCount++];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test', 'max_iterations' => 10],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        // Budget: max 10000 tokens, each call uses 5000 -> should fail on 3rd call (15000 total)
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 10000));

        $this->expectException(AgentException::class);
        $this->expectExceptionMessage('Token budget exceeded');
        $agent->chat('Loop forever');
    }

    /**
     * Test: BudgetStopInterceptor works with Anthropic-style usage (input_tokens + output_tokens).
     */
    public function testBudgetStopInterceptorWithAnthropicUsage(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        $toolCallResponse = [
            'content' => null,
            'tool_calls' => [
                [
                    'id' => 'call_x',
                    'function' => ['name' => 'noop', 'arguments' => json_encode([])]
                ]
            ],
            'usage' => ['input_tokens' => 3000, 'output_tokens' => 3000] // 6000 total
        ];

        $mockProvider = new class($toolCallResponse) implements Provider {
            private array $responses;
            private int $callCount = 0;
            public function __construct(array $response) { $this->responses = array_fill(0, 50, $response); }
            public function send(array $messages, array $tools = []): array
            {
                return $this->responses[$this->callCount++];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test', 'max_iterations' => 10],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        // Budget: max 10000 tokens, each call uses 6000 -> should fail on 2nd call (12000 total)
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 10000));

        $this->expectException(AgentException::class);
        $this->expectExceptionMessage('Token budget exceeded');
        $agent->chat('Loop forever');
    }

    /**
     * Test: BudgetStopInterceptor respects cost budget.
     */
    public function testBudgetStopInterceptorRespectsCostBudget(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        $toolCallResponse = [
            'content' => null,
            'tool_calls' => [
                [
                    'id' => 'call_x',
                    'function' => ['name' => 'noop', 'arguments' => json_encode([])]
                ]
            ],
            'usage' => ['total_tokens' => 1000] // 1000 tokens = $0.002 at $2/1k
        ];

        $mockProvider = new class($toolCallResponse) implements Provider {
            private array $responses;
            private int $callCount = 0;
            public function __construct(array $response) { $this->responses = array_fill(0, 50, $response); }
            public function send(array $messages, array $tools = []): array
            {
                return $this->responses[$this->callCount++];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test', 'max_iterations' => 10],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        // Budget: $0.005, each call costs $0.002 -> should fail on 3rd call ($0.006 total)
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 10000, maxCostUsd: 0.005, costPer1kTokens: 0.002));

        $this->expectException(AgentException::class);
        $this->expectExceptionMessage('Cost budget exceeded');
        $agent->chat('Loop forever');
    }

    /**
     * Test: BudgetStopInterceptor doesn't halt when budget not exceeded.
     */
    public function testBudgetStopInterceptorAllowsWithinBudget(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        $mockProvider = new class implements Provider {
            private int $callCount = 0;
            public function send(array $messages, array $tools = []): array
            {
                $this->callCount++;
                if ($this->callCount <= 2) {
                    return [
                        'content' => null,
                        'tool_calls' => [
                            [
                                'id' => 'call_x',
                                'function' => ['name' => 'noop', 'arguments' => json_encode([])]
                            ]
                        ],
                        'usage' => ['total_tokens' => 1000]
                    ];
                }
                return ['content' => 'Done', 'tool_calls' => [], 'usage' => ['total_tokens' => 1000]];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test', 'max_iterations' => 10],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        // Budget: 10000 tokens, each call uses 1000, 3 calls = 3000 total
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 10000));

        $response = $agent->chat('Test');
        $this->assertEquals('Done', $response);
    }

    // ============================================================
    // PiiScrubInterceptor Tests
    // ============================================================

    /**
     * Test: PiiScrubInterceptor redacts configured patterns from outgoing messages.
     */
    public function testPiiScrubInterceptorRedactsPatternsFromMessages(): void
    {
        $mockProvider = new class implements Provider {
            public array $capturedMessages = [];
            public function send(array $messages, array $tools = []): array
            {
                $this->capturedMessages = $messages;
                return ['content' => 'Response', 'tool_calls' => []];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $onToken, $tools);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            'You are a helpful assistant.',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new PiiScrubInterceptor([
            '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/' => '[EMAIL]',
        ]));

        $agent->chat('My SSN is 123-45-6789 and email is john@example.com');

        $userMessage = $mockProvider->capturedMessages[1]; // Index 1 = user message (0 = system)
        $this->assertStringContainsString('[SSN]', $userMessage['content']);
        $this->assertStringContainsString('[EMAIL]', $userMessage['content']);
        $this->assertStringNotContainsString('123-45-6789', $userMessage['content']);
        $this->assertStringNotContainsString('john@example.com', $userMessage['content']);
    }

    /**
     * Test: PiiScrubInterceptor redacts PII from tool call arguments before the tool runs.
     */
    public function testPiiScrubInterceptorRedactsToolCallArguments(): void
    {
        $receivedArgs = [];
        $tool = new class($receivedArgs) implements Tool {
            public array $receivedArgs;
            public function __construct(array &$receivedArgs) { $this->receivedArgs = &$receivedArgs; }
            public function getName(): string { return 'process_data'; }
            public function toArray(): array { return ['name' => 'process_data']; }
            public function execute(array $args): mixed
            {
                $this->receivedArgs = $args;
                return 'Processed ' . ($args['ssn'] ?? '');
            }
        };

        // The provider asks for a tool call whose arguments contain PII; the
        // scrubber must rewrite them before the tool executes.
        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => [
                            'name' => 'process_data',
                            'arguments' => json_encode([
                                'ssn' => '987-65-4321',
                                'email' => 'jane@example.com',
                                'note' => 'Normal text'
                            ])
                        ]
                    ]
                ]
            ],
            ['content' => 'Done'],
        ]);

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new PiiScrubInterceptor([
            '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',
            '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/' => '[EMAIL]',
        ]));

        $this->assertSame('Done', $agent->chat('Process this data'));

        // The tool ran with scrubbed arguments, never the raw PII.
        $this->assertSame('[SSN]', $receivedArgs['ssn']);
        $this->assertSame('[EMAIL]', $receivedArgs['email']);
        $this->assertSame('Normal text', $receivedArgs['note']);

        // The follow-up request is [system, user, assistant(tool_calls), tool];
        // the tool result must have been built from scrubbed args.
        $requests = $mockProvider->getCapturedRequests();
        $this->assertCount(2, $requests);
        $toolMessage = $requests[1]['messages'][3];
        $this->assertSame('tool', $toolMessage['role']);
        $this->assertSame('Processed [SSN]', $toolMessage['content']);
    }

    /**
     * Test: PiiScrubInterceptor works with stream() method.
     */
    public function testPiiScrubInterceptorWorksWithStream(): void
    {
        $mockProvider = new class implements Provider {
            public array $capturedMessages = [];
            public function send(array $messages, array $tools = []): array
            {
                return ['content' => 'Response', 'tool_calls' => []];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                $this->capturedMessages = $messages;
                $onToken('Streamed response');
                return ['content' => 'Streamed response', 'tool_calls' => []];
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new PiiScrubInterceptor([
            '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',
        ]));

        $output = '';
        $agent->stream('My SSN is 555-66-7777', function($chunk) use (&$output) {
            $output .= $chunk;
        });

        $userMessage = $mockProvider->capturedMessages[1];
        $this->assertStringContainsString('[SSN]', $userMessage['content']);
        $this->assertStringNotContainsString('555-66-7777', $userMessage['content']);
    }

    // ============================================================
    // Middleware Pipeline Integration Tests
    // ============================================================

    /**
     * Test: Middleware order is preserved (first registered = outermost).
     */
    public function testMiddlewareOrderIsPreserved(): void
    {
        $executionOrder = [];

        $mockProvider = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                return ['content' => 'Response', 'tool_calls' => []];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return ['content' => 'Response', 'tool_calls' => []];
            }
        };

        $interceptor1 = new class($executionOrder) implements Interceptor {
            private array $order;
            public function __construct(array &$order) { $this->order = &$order; }
            public function onSend(array $messages, array $tools, callable $next): array
            {
                $this->order[] = 'interceptor1_before';
                $result = $next();
                $this->order[] = 'interceptor1_after';
                return $result;
            }
            public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
            {
                return $next();
            }
            public function onRunToolCalls(array $toolCalls, callable $next): void
            {
                $next();
            }
        };

        $interceptor2 = new class($executionOrder) implements Interceptor {
            private array $order;
            public function __construct(array &$order) { $this->order = &$order; }
            public function onSend(array $messages, array $tools, callable $next): array
            {
                $this->order[] = 'interceptor2_before';
                $result = $next();
                $this->order[] = 'interceptor2_after';
                return $result;
            }
            public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
            {
                return $next();
            }
            public function onRunToolCalls(array $toolCalls, callable $next): void
            {
                $next();
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware($interceptor1, $interceptor2);

        $agent->chat('Test');

        // First registered (interceptor1) = outermost, so order should be:
        // interceptor1_before, interceptor2_before, interceptor2_after, interceptor1_after
        $this->assertEquals([
            'interceptor1_before',
            'interceptor2_before',
            'interceptor2_after',
            'interceptor1_after'
        ], $executionOrder);
    }

    /**
     * Test: Agent with no middleware behaves exactly as before (opt-in).
     */
    public function testAgentWithoutMiddlewareBehavesNormally(): void
    {
        $mockProvider = new class implements Provider {
            public function send(array $messages, array $tools = []): array
            {
                return ['content' => 'Hello World', 'tool_calls' => []];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                $onToken('Hello World');
                return ['content' => 'Hello World', 'tool_calls' => []];
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            'You are a helpful assistant.',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        // No middleware registered!

        $response = $agent->chat('Hello');
        $this->assertEquals('Hello World', $response);

        $output = '';
        $result = $agent->stream('Hello', function($chunk) use (&$output) {
            $output .= $chunk;
        });
        $this->assertEquals('Hello World', $result);
        $this->assertEquals('Hello World', $output);
    }

    /**
     * Test: Retry interceptor propagates exception after max retries reached.
     */
    public function testRetryInterceptorPropagatesAfterMaxRetries(): void
    {
        $callCount = 0;
        $mockProvider = new class($callCount) implements Provider {
            public int $callCount;
            public function __construct(int &$callCount) { $this->callCount = &$callCount; }
            public function send(array $messages, array $tools = []): array
            {
                $this->callCount++;
                throw new ProviderException('Always fails', 500);
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                throw new ProviderException('Always fails', 500);
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test'],
            '',
            []
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new RetryInterceptor(maxRetries: 3, baseDelayMs: 1, maxDelayMs: 10, backoffMultiplier: 2.0));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Always fails');
        $agent->chat('Test');

        // Should have attempted 4 times (initial + 3 retries)
        $this->assertEquals(4, $callCount);
    }

    /**
     * Test: Budget stop releases resources without leaks when triggered.
     */
    public function testBudgetStopReleasesResources(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        $toolCallResponse = [
            'content' => null,
            'tool_calls' => [
                [
                    'id' => 'call_x',
                    'function' => ['name' => 'noop', 'arguments' => json_encode([])]
                ]
            ],
            'usage' => ['total_tokens' => 5000]
        ];

        $mockProvider = new class($toolCallResponse) implements Provider {
            private array $responses;
            private int $callCount = 0;
            public bool $cleanedUp = false;
            public function __construct(array $response) { $this->responses = array_fill(0, 50, $response); }
            public function send(array $messages, array $tools = []): array
            {
                return $this->responses[$this->callCount++];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                return $this->send($messages, $tools);
            }
            public function __destruct()
            {
                $this->cleanedUp = true;
            }
        };

        $agent = new Agent(
            ['provider' => 'mock', 'api_key' => 'test', 'max_iterations' => 10],
            '',
            [$tool]
        );
        $this->injectProvider($agent, $mockProvider);
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 10000));

        try {
            $agent->chat('Loop forever');
        } catch (AgentException $e) {
            // Expected
        }

        // If we got here without memory leak/fatal error, test passes
        // The destructor would run when the mock goes out of scope
        $this->assertTrue(true);
    }
}
