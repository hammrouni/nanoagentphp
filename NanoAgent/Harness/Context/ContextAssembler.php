<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Context;

interface ContextAssembler
{
    /**
     * Assemble a RunContext from validated input.
     *
     * @param array<string, mixed> $input
     */
    public function assemble(array $input): RunContext;

    /**
     * Build a deterministically trimmed message/context list within a token budget.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public function build(array $messages, int $tokenBudget): array;
}
