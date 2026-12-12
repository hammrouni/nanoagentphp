<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Usage\UsageNormalizer;

/**
 * Interceptor that logs every provider call and tool batch: duration, sizes,
 * token usage, requested tools and errors.
 *
 * The logger is either a PSR-3 logger (any object with
 * log($level, $message, array $context)) such as Monolog, or a plain callable
 * fn(string $level, string $message, array $context). No dependency needed.
 *
 * Levels: 'info' for completed calls, 'error' for failures (the exception is
 * logged, then rethrown unchanged).
 *
 * Usage:
 * ```php
 * $agent->middleware(new LoggingInterceptor($monolog));
 * $agent->middleware(new LoggingInterceptor(fn($level, $msg, $ctx) => error_log("[$level] $msg")));
 * ```
 *
 * Privacy: message and tool-argument content is NOT logged unless
 * logContent is true. If you turn it on, register PiiScrubInterceptor before
 * this one so the logged text is already scrubbed. Model output is not
 * scrubbed by PiiScrubInterceptor.
 */
final class LoggingInterceptor implements Interceptor
{
    /** @var callable(string, string, array): void */
    private $write;

    private bool $logContent;
    private int $maxContentLength;

    /**
     * @param object|callable $logger PSR-3 logger, or fn(string $level, string $message, array $context).
     * @param bool $logContent Also log the last outgoing message, the answer text and tool arguments.
     * @param int $maxContentLength Logged content is cut to this many characters.
     */
    public function __construct($logger, bool $logContent = false, int $maxContentLength = 500)
    {
        if (is_object($logger) && !$logger instanceof \Closure && method_exists($logger, 'log')) {
            $this->write = static function (string $level, string $message, array $context) use ($logger): void {
                $logger->log($level, $message, $context);
            };
        } elseif (is_callable($logger)) {
            $this->write = static function (string $level, string $message, array $context) use ($logger): void {
                $logger($level, $message, $context);
            };
        } else {
            throw new \InvalidArgumentException('Logger must be a PSR-3 logger (log() method) or a callable($level, $message, $context)');
        }
        if ($maxContentLength <= 0) {
            throw new \InvalidArgumentException('maxContentLength must be > 0');
        }

        $this->logContent = $logContent;
        $this->maxContentLength = $maxContentLength;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        return $this->logCall('send', $messages, $tools, $next);
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        return $this->logCall('stream', $messages, $tools, $next);
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $names = array_map(static fn($c): string => (string) ($c['function']['name'] ?? '?'), $toolCalls);
        $context = ['tools' => $names];
        if ($this->logContent) {
            $context['arguments'] = array_map(
                fn($c): string => $this->cut((string) ($c['function']['arguments'] ?? '')),
                $toolCalls
            );
        }

        $start = microtime(true);
        try {
            $next();
        } catch (\Throwable $e) {
            $context['duration_ms'] = self::ms($start);
            $this->write('error', sprintf('Tool batch failed after %d ms: %s', $context['duration_ms'], $e->getMessage()), $context + self::errorContext($e));
            throw $e;
        }

        $context['duration_ms'] = self::ms($start);
        $this->write('info', sprintf('Ran %d tool call(s) [%s] in %d ms', count($names), implode(', ', $names), $context['duration_ms']), $context);
    }

    /**
     * @param callable(): array $next
     */
    private function logCall(string $mode, array $messages, array $tools, callable $next): array
    {
        $context = [
            'mode' => $mode,
            'messages' => count($messages),
            'tools_offered' => count($tools),
        ];
        if ($this->logContent && $messages !== []) {
            $last = $messages[array_key_last($messages)];
            $context['last_message'] = $this->cut(is_string($last['content'] ?? null) ? $last['content'] : '');
        }

        $start = microtime(true);
        try {
            $response = $next();
        } catch (\Throwable $e) {
            $context['duration_ms'] = self::ms($start);
            $this->write('error', sprintf('LLM call failed after %d ms: %s', $context['duration_ms'], $e->getMessage()), $context + self::errorContext($e));
            throw $e;
        }

        $usage = UsageNormalizer::fromResponse($response['usage'] ?? null);
        $toolNames = array_map(
            static fn($c): string => (string) ($c['function']['name'] ?? '?'),
            is_array($response['tool_calls'] ?? null) ? $response['tool_calls'] : []
        );

        $context['duration_ms'] = self::ms($start);
        $context['prompt_tokens'] = $usage['prompt_tokens'];
        $context['completion_tokens'] = $usage['completion_tokens'];
        $context['total_tokens'] = $usage['total_tokens'];
        $context['tool_calls'] = $toolNames;
        $context['cached'] = !empty($response['cached']);
        if (isset($response['provider'])) {
            $context['provider'] = $response['provider'];
        }
        if ($this->logContent) {
            $context['content'] = $this->cut(is_string($response['content'] ?? null) ? $response['content'] : '');
        }

        $this->write('info', sprintf(
            'LLM %s ok in %d ms: %d tokens%s%s',
            $mode,
            $context['duration_ms'],
            $usage['total_tokens'],
            $toolNames === [] ? '' : ', tools requested: ' . implode(', ', $toolNames),
            $context['cached'] ? ' (cached)' : ''
        ), $context);

        return $response;
    }

    private function write(string $level, string $message, array $context): void
    {
        ($this->write)($level, $message, $context);
    }

    private function cut(string $text): string
    {
        if (strlen($text) <= $this->maxContentLength) {
            return $text;
        }
        // Drop a multi-byte UTF-8 character cut in half at the end.
        $cut = substr($text, 0, $this->maxContentLength);
        if (preg_match('//u', $cut) !== 1) {
            $cut = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut);
        }
        return $cut . '…';
    }

    private static function ms(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }

    /**
     * @return array<string, mixed>
     */
    private static function errorContext(\Throwable $e): array
    {
        return [
            'exception' => get_class($e),
            'error' => $e->getMessage(),
            'code' => $e->getCode(),
        ];
    }
}
