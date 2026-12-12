<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Middleware;

/**
 * Interface for middleware that can be executed in a pipeline.
 */
interface Middleware
{
    /**
     * Handle the request and optionally call the next middleware.
     *
     * @param mixed $context The context object passed through the pipeline.
     * @param callable $next A callable that executes the next middleware or the final target.
     * @return mixed The response from the pipeline.
     */
    public function handle(mixed $context, callable $next): mixed;
}
