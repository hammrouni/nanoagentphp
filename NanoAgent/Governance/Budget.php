<?php
declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * @immutable Properties are @readonly (PHP 8.0 has no readonly keyword); do not modify them.
 */
class Budget
{
    public function __construct(
        public int $maxTokens,
        public int $maxCost,
        public int $maxTimeSeconds
    ) {}
}
