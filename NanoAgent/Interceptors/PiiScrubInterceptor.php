<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;

/**
 * Interceptor that scrubs PII (Personally Identifiable Information) from outgoing content.
 * 
 * Applies configurable regex patterns to redact sensitive data before it's sent to the provider.
 * Works on both messages content and tool call arguments.
 * 
 * Usage:
 * ```php
 * $agent->middleware(new PiiScrubInterceptor([
 *     '/\b\d{3}-\d{2}-\d{4}\b/' => '[SSN]',           // SSN
 *     '/\b\d{4}[\s-]?\d{4}[\s-]?\d{4}[\s-]?\d{4}\b/' => '[CREDIT_CARD]', // Credit card
 *     '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,}\b/' => '[EMAIL]', // Email
 *     '/\b(?:\+?1[-.\s]?)?\(?\d{3}\)?[-.\s]?\d{3}[-.\s]?\d{4}\b/' => '[PHONE]', // Phone
 * ]));
 * ```
 */
final class PiiScrubInterceptor implements Interceptor
{
    /** @var array<string, string> Pattern => replacement */
    private array $patterns = [];

    /**
     * @param array<string, string> $patterns Map of regex pattern => replacement string
     */
    public function __construct(array $patterns = [])
    {
        foreach ($patterns as $pattern => $replacement) {
            $this->addPattern($pattern, $replacement);
        }
    }

    /**
     * Add a scrubbing pattern.
     * 
     * @param string $pattern PCRE regex pattern
     * @param string $replacement Replacement string
     */
    public function addPattern(string $pattern, string $replacement): void
    {
        // Validate that the pattern is a valid regex
        if (@preg_match($pattern, '') === false) {
            throw new \InvalidArgumentException("Invalid regex pattern: $pattern");
        }
        $this->patterns[$pattern] = $replacement;
    }

    /**
     * Remove a scrubbing pattern.
     */
    public function removePattern(string $pattern): void
    {
        unset($this->patterns[$pattern]);
    }

    /**
     * Get all registered patterns.
     * 
     * @return array<string, string>
     */
    public function getPatterns(): array
    {
        return $this->patterns;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        $scrubbedMessages = $this->scrubMessages($messages);
        return $next($scrubbedMessages, $tools);
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        $scrubbedMessages = $this->scrubMessages($messages);
        return $next($scrubbedMessages, $onToken, $tools);
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $scrubbedToolCalls = $this->scrubToolCalls($toolCalls);
        $next($scrubbedToolCalls);
    }

    /**
     * Scrub PII from message content.
     * 
     * @param array $messages
     * @return array
     */
    private function scrubMessages(array $messages): array
    {
        $result = [];
        foreach ($messages as $message) {
            $scrubbed = $message;
            if (isset($scrubbed['content']) && is_string($scrubbed['content'])) {
                $scrubbed['content'] = $this->scrubString($scrubbed['content']);
            }
            $result[] = $scrubbed;
        }
        return $result;
    }

    /**
     * Scrub PII from tool call arguments.
     * 
     * @param array $toolCalls
     * @return array
     */
    private function scrubToolCalls(array $toolCalls): array
    {
        $result = [];
        foreach ($toolCalls as $toolCall) {
            $scrubbed = $toolCall;
            if (isset($scrubbed['function']['arguments']) && is_string($scrubbed['function']['arguments'])) {
                $scrubbed['function']['arguments'] = $this->scrubString($scrubbed['function']['arguments']);
            }
            $result[] = $scrubbed;
        }
        return $result;
    }

    /**
     * Apply all patterns to a string.
     * 
     * @param string $input
     * @return string
     */
    private function scrubString(string $input): string
    {
        $output = $input;
        foreach ($this->patterns as $pattern => $replacement) {
            // preg_replace() returns null on a PCRE runtime error (e.g. backtrack
            // limit or invalid UTF-8); never send the unscrubbed text in that case.
            $scrubbed = preg_replace($pattern, $replacement, $output);
            if ($scrubbed === null) {
                throw new \RuntimeException(
                    "PII scrub pattern $pattern failed: " . preg_last_error_msg()
                );
            }
            $output = $scrubbed;
        }
        return $output;
    }
}
