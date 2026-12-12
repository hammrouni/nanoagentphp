<?php

declare(strict_types=1);

namespace NanoAgent\Interceptors;

use NanoAgent\Contracts\Interceptor;
use NanoAgent\Contracts\Provider;
use NanoAgent\Exceptions\ProviderException;

/**
 * Interceptor that sends a failed provider call to backup providers, in order.
 *
 * When the primary call throws a ProviderException (network error, 5xx, 429...),
 * the same messages and tools go to the first fallback; if that fails too, to
 * the next one. The first success is returned. If every provider fails, a
 * ProviderException naming the primary and last errors is thrown.
 *
 * The response is tagged with the 'model' and 'provider' that served it, so
 * Agent::usage() prices it at the fallback's own rate.
 *
 * Usage:
 * ```php
 * $agent = new Agent(new OpenAI($openAiKey));
 * $agent->middleware(
 *     new FallbackInterceptor([new Groq($groqKey), new DeepSeek($deepSeekKey)]),
 *     new RetryInterceptor(maxRetries: 2),   // inner: retries the primary first
 * );
 * ```
 *
 * Fallback providers are called directly: interceptors registered AFTER this
 * one (inner) do not run for them. Register PiiScrubInterceptor BEFORE it so
 * fallbacks also receive scrubbed messages.
 *
 * Streaming: if the primary already streamed some tokens before failing, the
 * fallback streams its whole answer again to the same callback.
 */
final class FallbackInterceptor implements Interceptor
{
    /** @var list<Provider> */
    private array $fallbacks;

    /** @var callable(\Throwable): bool */
    private $shouldFallback;

    private int $fallbackCount = 0;

    private ?string $lastServedBy = null;

    /**
     * @param list<Provider> $fallbacks Backup providers, tried in order.
     * @param (callable(\Throwable): bool)|null $shouldFallback Decides which errors trigger a
     *        fallback. Default: any ProviderException. Other exceptions propagate at once.
     */
    public function __construct(array $fallbacks, ?callable $shouldFallback = null)
    {
        if ($fallbacks === []) {
            throw new \InvalidArgumentException('FallbackInterceptor needs at least one fallback provider');
        }
        foreach ($fallbacks as $i => $fallback) {
            if (!$fallback instanceof Provider) {
                throw new \InvalidArgumentException("Fallback #$i must implement " . Provider::class);
            }
        }

        $this->fallbacks = array_values($fallbacks);
        $this->shouldFallback = $shouldFallback
            ?? static fn(\Throwable $e): bool => $e instanceof ProviderException;
    }

    public function onSend(array $messages, array $tools, callable $next): array
    {
        return $this->run(
            $next,
            static fn(Provider $p): array => $p->send($messages, $tools)
        );
    }

    public function onStream(array $messages, callable $onToken, array $tools, callable $next): array
    {
        return $this->run(
            $next,
            static fn(Provider $p): array => $p->stream($messages, $onToken, $tools)
        );
    }

    public function onRunToolCalls(array $toolCalls, callable $next): void
    {
        $next();
    }

    /**
     * How many calls were answered by a fallback instead of the primary.
     */
    public function getFallbackCount(): int
    {
        return $this->fallbackCount;
    }

    /**
     * "primary" or the short class name of the fallback that served the last
     * call; null before the first call.
     */
    public function getLastServedBy(): ?string
    {
        return $this->lastServedBy;
    }

    /**
     * @param callable(): array $primary
     * @param callable(Provider): array $callFallback
     * @return array
     */
    private function run(callable $primary, callable $callFallback): array
    {
        try {
            $response = $primary();
            $this->lastServedBy = 'primary';
            return $response;
        } catch (\Throwable $primaryError) {
            if (!($this->shouldFallback)($primaryError)) {
                throw $primaryError;
            }
        }

        $lastError = $primaryError;
        foreach ($this->fallbacks as $fallback) {
            try {
                $response = $callFallback($fallback);
            } catch (\Throwable $e) {
                if (!($this->shouldFallback)($e)) {
                    throw $e;
                }
                $lastError = $e;
                continue;
            }

            $name = self::shortName($fallback);
            $model = self::modelOf($fallback);
            if ($model !== '' && !isset($response['model'])) {
                $response['model'] = $model;
            }
            if (!isset($response['provider'])) {
                $response['provider'] = $name;
            }

            $this->fallbackCount++;
            $this->lastServedBy = $name;
            return $response;
        }

        $code = (int) $lastError->getCode();
        throw new ProviderException(
            sprintf(
                'All providers failed. Primary: %s. Last fallback: %s',
                $primaryError->getMessage(),
                $lastError->getMessage()
            ),
            $code,
            $lastError
        );
    }

    private static function shortName(Provider $provider): string
    {
        $class = get_class($provider);
        $at = strpos($class, '@anonymous');
        if ($at !== false) {
            $class = substr($class, 0, $at);
        }
        $pos = strrpos($class, '\\');
        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * The built-in providers keep their model in a (private) `model` property;
     * read it the same way Agent does for usage accounting. '' when absent.
     */
    private static function modelOf(Provider $provider): string
    {
        $reflection = new \ReflectionObject($provider);
        if (!$reflection->hasProperty('model')) {
            return '';
        }
        $property = $reflection->getProperty('model');
        $property->setAccessible(true);
        if (!$property->isInitialized($provider)) {
            return '';
        }
        $value = $property->getValue($provider);
        return is_string($value) ? $value : '';
    }
}
