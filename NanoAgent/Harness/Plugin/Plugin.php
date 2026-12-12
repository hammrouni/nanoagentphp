<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Plugin;

interface Plugin
{
    public function name(): string;
    /** @return array<string, mixed> */
    public function services(): array;
}
