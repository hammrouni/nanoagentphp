<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Context;

/**
 * Encapsulates the execution limits for an agent loop.
 */
class LoopLimits
{
    public function __construct(
        /** @readonly */ public int $maxIterations = 10,
        /** @readonly */ public int $maxProviderCalls = 100,
        /** @readonly */ public int $maxToolCalls = 50,
        /** @readonly */ public ?float $deadline = null
    ) {
    }

    public function isExpired(int $iterations, int $providerCalls, int $toolCalls): bool
    {
        if ($iterations > $this->maxIterations) {
            return true;
        }
        if ($providerCalls > $this->maxProviderCalls) {
            return true;
        }
        if ($toolCalls > $this->maxToolCalls) {
            return true;
        }
        if ($this->deadline !== null && microtime(true) > $this->deadline) {
            return true;
        }
        return false;
    }
}
