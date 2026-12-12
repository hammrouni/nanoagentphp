<?php

declare(strict_types=1);

namespace NanoAgent;

/**
 * One framed event yielded by Agent::streamSSE().
 *
 * The wire form is always a JSON object with a "type" key whose value is one
 * of the TYPE_* constants, plus the fields that go with that type. Every
 * field of a type is always present (nullable fields are null, never omitted),
 * so a consumer can read event.field without a guard. See docs/sse-framing.md.
 */
final class StreamEvent
{
    public const TYPE_TOKEN = 'token';
    public const TYPE_TOOL  = 'tool';
    public const TYPE_DONE  = 'done';

    public const PHASE_START = 'start';
    public const PHASE_END   = 'end';

    /** @readonly One of the TYPE_* constants. */
    public string $type;

    /**
     * @readonly
     * @var array<string, mixed> Every field except "type", keyed by name.
     */
    public array $data;

    /**
     * @param string $type One of the TYPE_* constants.
     * @param array<string, mixed> $data Every field except "type".
     */
    private function __construct(string $type, array $data)
    {
        $this->type = $type;
        $this->data = $data;
    }

    /**
     * A text delta from the assistant.
     *
     * @param string $content Text delta. Never empty: empty provider deltas are dropped.
     */
    public static function token(string $content): self
    {
        return new self(self::TYPE_TOKEN, ['content' => $content]);
    }

    /**
     * A tool call and, once it has run, its result.
     *
     * @param string $phase PHASE_START before the tool runs, PHASE_END after.
     * @param string $id Provider-assigned tool call id, pairs the start and end events.
     * @param string $name Registered tool name.
     * @param int $index Zero-based position of this call within its provider round.
     * @param string $arguments Raw JSON arguments exactly as the model produced them.
     * @param string|null $result null on PHASE_START; the tool's output as a string on PHASE_END.
     */
    public static function tool(string $phase, string $id, string $name, int $index, string $arguments, ?string $result): self
    {
        return new self(self::TYPE_TOOL, [
            'phase'     => $phase,
            'id'        => $id,
            'name'      => $name,
            'index'     => $index,
            'arguments' => $arguments,
            'result'    => $result,
        ]);
    }

    /**
     * Terminal event. Exactly one per successful run, and nothing after it.
     *
     * @param string $content Full text of the final assistant message.
     * @param int $toolCalls Number of tool calls executed during the run.
     */
    public static function done(string $content, int $toolCalls): self
    {
        return new self(self::TYPE_DONE, ['content' => $content, 'tool_calls' => $toolCalls]);
    }

    /**
     * Wire form as an array: "type" first, then the fields of this event type.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['type' => $this->type] + $this->data;
    }

    /**
     * Wire form as JSON, ready to put on an SSE "data:" line.
     *
     * The flags match the ones executeToolCallsInternal() uses for tool results,
     * so non-ASCII text and slashes stay readable on the wire. json_encode()
     * escapes newlines inside content, which is what keeps a value on one line.
     */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
