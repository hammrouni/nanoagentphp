<?php

declare(strict_types=1);

namespace NanoAgent\Guardrail;

/**
 * Immutable guardrail configuration for tool execution.
 *
 * A guardrail optionally blocks calls to forbidden tools (stop list) and/or
 * validates a tool call's JSON-decoded arguments against the tool's JSON
 * Schema before `execute` is invoked. A guardrail with neither a stop list
 * nor schema validation enabled is equivalent to no guardrails at all.
 *
 * @psalm-immutable
 */
final class Guardrail
{
    /** @var list<string> Tool names that must be refused before execution. */
    private array $stopList;

    /** @var bool Whether to validate decoded arguments against the tool schema. */
    private bool $validateArguments;

    /**
     * @param list<string> $stopList
     * @param bool $validateArguments
     */
    private function __construct(array $stopList = [], bool $validateArguments = false)
    {
        $this->stopList = $stopList;
        $this->validateArguments = $validateArguments;
    }

    /**
     * No guardrails at all: nothing is blocked and nothing is validated.
     */
    public static function none(): self
    {
        return new self([], false);
    }

    /**
     * Refuse calls to the named tools before execution.
     *
     * @param list<string> $tools Tool names to put on the stop list.
     */
    public static function withStopList(array $tools): self
    {
        return new self(array_values($tools), false);
    }

    /**
     * Enable validation of decoded arguments against the tool JSON Schema.
     *
     * @param bool $enable
     */
    public static function validateArguments(bool $enable = true): self
    {
        return new self([], $enable);
    }

    /**
     * Copy of this guardrail that also refuses the named tools, so a stop list
     * and argument validation can be combined:
     * `Guardrail::validateArguments()->alsoBlocking(['shell'])`.
     *
     * @param list<string> $tools Tool names to add to the stop list.
     */
    public function alsoBlocking(array $tools): self
    {
        return new self(
            array_values(array_unique(array_merge($this->stopList, array_values($tools)))),
            $this->validateArguments
        );
    }

    /**
     * Copy of this guardrail with argument validation switched on (or off):
     * `Guardrail::withStopList(['shell'])->alsoValidating()`.
     */
    public function alsoValidating(bool $enable = true): self
    {
        return new self($this->stopList, $enable);
    }

    /**
     * Stop list of tool names (copy).
     *
     * @return list<string>
     */
    public function stopList(): array
    {
        return $this->stopList;
    }

    public function validatesArguments(): bool
    {
        return $this->validateArguments;
    }
}
