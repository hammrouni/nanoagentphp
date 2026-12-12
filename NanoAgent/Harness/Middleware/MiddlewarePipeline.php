<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Middleware;

/**
 * Executes a sequence of middleware around a final callable.
 */
class MiddlewarePipeline
{
    /** @var Middleware[] */
    private array $middleware = [];

    public function add(Middleware $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    /**
     * @param mixed $context
     * @param callable $target The final callable to execute after all middleware.
     * @return mixed
     */
    public function process(mixed $context, callable $target): mixed
    {
        return $this->createRunner($this->middleware, $target)($context);
    }

    /**
     * @param Middleware[] $middleware
     * @param callable $target
     * @return callable
     */
    private function createRunner(array $middleware, callable $target): callable
    {
        if (empty($middleware)) {
            return $target;
        }

        $current = array_shift($middleware);
        $next = $this->createRunner($middleware, $target);

        return fn(mixed $context) => $current->handle($context, $next);
    }
}
