<?php

declare(strict_types=1);

namespace NanoAgent\Contracts;

/**
 * Interface for middleware interceptors that wrap provider operations.
 * 
 * Interceptors are executed in registration order (first registered = outermost).
 * Each interceptor can:
 * - Modify the request before it's sent
 * - Decide whether to proceed or short-circuit
 * - Modify the response after it's received
 * - Handle exceptions and optionally retry
 */
interface Interceptor
{
    /**
     * Called before a provider's send() method.
     * 
     * @param array $messages The conversation messages
     * @param array $tools Available tool definitions
     * @param callable $next The next interceptor in the chain (or the actual provider call)
     * @return array The provider response (content, tool_calls)
     */
    public function onSend(array $messages, array $tools, callable $next): array;

    /**
     * Called before a provider's stream() method.
     * 
     * @param array $messages The conversation messages
     * @param callable $onToken Callback for streaming tokens
     * @param array $tools Available tool definitions
     * @param callable $next The next interceptor in the chain
     * @return array The final accumulated response
     */
    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array;

    /**
     * Called before executing a batch of tool calls.
     * 
     * @param array $toolCalls The tool calls to execute
     * @param callable $next The next interceptor in the chain (or the actual tool execution)
     * @return void Results are appended to history by the agent
     */
    public function onRunToolCalls(array $toolCalls, callable $next): void;
}
