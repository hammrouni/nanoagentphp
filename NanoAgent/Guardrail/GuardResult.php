<?php

declare(strict_types=1);

namespace NanoAgent\Guardrail;

/**
 * The outcome of a guardrail check: ok, denied, or invalid.
 *
 * `code` is one of `ok`, `tool_denied`, or `invalid_arguments`. `tool` names
 * the offending tool. `field` names the offending field when applicable
 * (schema violations), otherwise null. `message` is a human-readable reason.
 *
 * @psalm-immutable
 */
final class GuardResult
{
    public const CODE_OK = 'ok';
    public const CODE_TOOL_DENIED = 'tool_denied';
    public const CODE_INVALID_ARGUMENTS = 'invalid_arguments';

    private string $code;
    private string $tool;
    private ?string $field;
    private string $message;

    /**
     * @param string $code One of CODE_* constants.
     * @param string $tool Tool name.
     * @param string|null $field Offending field path, or null.
     * @param string $message Human-readable reason.
     */
    private function __construct(string $code, string $tool, ?string $field, string $message)
    {
        $this->code = $code;
        $this->tool = $tool;
        $this->field = $field;
        $this->message = $message;
    }

    public static function ok(string $tool): self
    {
        return new self(self::CODE_OK, $tool, null, '');
    }

    public static function denied(string $tool, string $reason): self
    {
        return new self(self::CODE_TOOL_DENIED, $tool, null, $reason);
    }

    public static function invalid(string $tool, string $field, string $message): self
    {
        return new self(self::CODE_INVALID_ARGUMENTS, $tool, $field, $message);
    }

    /**
     * Return a copy with the tool name replaced (used when the validator
     * reports a violation before the Agent knows the tool name).
     */
    public function withTool(string $tool): self
    {
        return new self($this->code, $tool, $this->field, $this->message);
    }

    public function code(): string
    {
        return $this->code;
    }

    public function tool(): string
    {
        return $this->tool;
    }

    public function field(): ?string
    {
        return $this->field;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function isOk(): bool
    {
        return $this->code === self::CODE_OK;
    }

    public function isDenied(): bool
    {
        return $this->code === self::CODE_TOOL_DENIED;
    }

    public function isInvalid(): bool
    {
        return $this->code === self::CODE_INVALID_ARGUMENTS;
    }

    /**
     * Render the structured tool-result content fed back to the model loop.
     *
     * @return array{code: string, tool: string, field?: string, message: string}
     */
    public function toResultArray(): array
    {
        $result = [
            'code' => $this->code,
            'tool' => $this->tool,
            'message' => $this->message,
        ];
        if ($this->field !== null) {
            $result['field'] = $this->field;
        }
        return $result;
    }
}
