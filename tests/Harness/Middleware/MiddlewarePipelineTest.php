<?php

declare(strict_types=1);

namespace NanoAgent\Tests\Harness\Middleware;

use NanoAgent\Harness\Middleware\Middleware;
use NanoAgent\Harness\Middleware\MiddlewarePipeline;
use PHPUnit\Framework\TestCase;
use Exception;

class MiddlewarePipelineTest extends TestCase
{
    /** @var array<int, string> */
    public array $log = [];

    public function testExecutionOrder(): void
    {
        $pipeline = new MiddlewarePipeline();

        $pipeline->add(new class($this) implements Middleware {
            public function __construct(private MiddlewarePipelineTest $testCase) {}
            public function handle(mixed $context, callable $next): mixed {
                $this->testCase->log[] = 'first';
                return $next($context);
            }
        });

        $pipeline->add(new class($this) implements Middleware {
            public function __construct(private MiddlewarePipelineTest $testCase) {}
            public function handle(mixed $context, callable $next): mixed {
                $this->testCase->log[] = 'second';
                return $next($context);
            }
        });

        $result = $pipeline->process('ctx', fn($c) => 'target');

        $this->assertEquals(['first', 'second'], $this->log);
        $this->assertEquals('target', $result);
    }

    public function testShortCircuit(): void
    {
        $pipeline = new MiddlewarePipeline();

        $pipeline->add(new class implements Middleware {
            public function handle(mixed $context, callable $next): mixed {
                return 'short-circuit';
            }
        });

        $pipeline->add(new class implements Middleware {
            public function handle(mixed $context, callable $next): mixed {
                throw new Exception('Should not reach here');
            }
        });

        $result = $pipeline->process('ctx', fn($c) => 'target');

        $this->assertEquals('short-circuit', $result);
    }

    public function testExceptionPropagation(): void
    {
        $pipeline = new MiddlewarePipeline();

        $pipeline->add(new class implements Middleware {
            public function handle(mixed $context, callable $next): mixed {
                throw new Exception('Pipeline error');
            }
        });

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Pipeline error');

        $pipeline->process('ctx', fn($c) => 'target');
    }
}
