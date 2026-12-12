<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

class ApprovalService
{
    /** @var callable(ApprovalRequest): bool */
    private $callback;

    /** @param callable(ApprovalRequest): bool $callback */
    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    public function approve(ApprovalRequest $request): bool
    {
        return ($this->callback)($request);
    }
}
