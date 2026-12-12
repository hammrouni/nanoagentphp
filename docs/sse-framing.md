# SSE framing: typed stream events

`Agent::streamSSE()` is an opt-in alternative to `stream()`. Where `stream()` pushes raw text deltas into a callback, `streamSSE()` yields typed events as a generator, so an HTTP handler can forward each one as a Server-Sent Event and a browser can dispatch on `type` instead of guessing what a chunk means.

- [API](#api)
- [Event schema](#event-schema)
- [How provider chunks become events](#how-provider-chunks-become-events)
- [Serving the stream](#serving-the-stream)
- [Browser consumer](#browser-consumer)
- [What does not change](#what-does-not-change)

## API

```php
namespace NanoAgent;

final class StreamEvent
{
    /** @readonly One of the TYPE_* constants on this class. */
    public string $type;

    /** @readonly @var array<string, mixed> Every field except `type`, keyed by name. */
    public array $data;

    public const TYPE_TOKEN = 'token';
    public const TYPE_TOOL  = 'tool';
    public const TYPE_DONE  = 'done';

    /** Text delta. */
    public static function token(string $content): self;

    /**
     * Tool call and its result, in one event.
     * $phase is 'start' before the tool runs and 'end' after it.
     */
    public static function tool(string $phase, string $id, string $name, int $index, string $arguments, ?string $result): self;

    /** Terminal event. Exactly one per generator run. */
    public static function done(string $content, int $toolCalls): self;

    /** Wire form: `['type' => ..., ...$data]`, ready for json_encode(). */
    public function toArray(): array;

    public function toJson(): string;
}

class Agent
{
    /**
     * @return \Generator<int, StreamEvent, mixed, string>
     *     Yields token, tool and done events in order; returns the final
     *     aggregated text (the same value stream() returns) when complete.
     * @throws \NanoAgent\Exceptions\AgentException  When the tool-call loop exceeds maxIterations.
     * @throws \NanoAgent\Exceptions\ProviderException When the provider request fails.
     */
    public function streamSSE(string $message): \Generator;
}
```

Design decisions:

- **Yield objects, not arrays.** `StreamEvent` is the single place that knows the field names. A consumer can match on `$event->type` (a `TYPE_*` constant) and call `toArray()` only at the HTTP boundary. The generator returns the final text as its return value, mirroring `stream()`.

- **Events are buffered per provider round, then yielded.** Providers deliver tokens through a callback that runs inside `HttpClient::stream()`'s write callback; PHP generators cannot yield from inside a nested callback, so `streamSSE()` collects the round's token events and yields them once the provider call returns. The ordering guarantee is therefore per round, not per byte: within one provider round, token events keep their arrival order, and they are all yielded before that round's tool events.

- **Errors are thrown, not yielded.** `stream()` throws `ProviderException` and `AgentException`; `streamSSE()` throws the same exceptions from the same places. This keeps the set of event types at exactly three and means the task says "only the documented event types" literally. The HTTP handler in [Serving the stream](#serving-the-stream) turns an exception into its own error frame.

- **`stream()` is untouched.** `streamSSE()` shares `executeWithMiddleware()`, `runToolCalls()` and `persistHistory()` with `chat()` and `stream()`, so middleware, history persistence and the iteration cap behave identically. The tool execution loop is not duplicated.

## Event schema

Every event is a JSON object on the wire. `type` is always present; the other fields depend on it. Fields marked `?` can be `null` and are never omitted, so a consumer can read `event.field` without a guard.

### `token`

A text delta from the assistant. Concatenating every `token.content` of a run gives the `done.content` of that run.

| Field | Type | Meaning |
| --- | --- | --- |
| `type` | `"token"` | |
| `content` | `string` | Text delta. May contain any UTF-8; never empty (empty provider deltas are dropped). |

```json
{"type":"token","content":"The sum is "}
```

### `tool`

A tool call. Each tool call produces two `tool` events: one with `phase: "start"` when the model asks for it, one with `phase: "end"` once the tool has returned.

| Field | Type | Meaning |
| --- | --- | --- |
| `type` | `"tool"` | |
| `phase` | `"start"` \| `"end"` | Whether the tool is about to run or has finished. |
| `id` | `string` | Provider-assigned tool call id. Unique within a run; pairs the `start` and `end` events and matches `tool_call_id` in the conversation history. Falls back to `"call_<index>"` when the provider sends none. |
| `name` | `string` | Registered tool name. |
| `index` | `int` | Zero-based position of this call within the provider round. Stable across `start`/`end`. |
| `arguments` | `string` | Raw JSON arguments exactly as the model produced them (not decoded), so the consumer can show or log what was asked. |
| `result` | `string` \| `null` | `null` on `start`. On `end`, the tool's output as a string: a string result verbatim, a non-string result JSON-encoded, and an error message prefixed `Error executing tool:` if the tool threw. The same string is fed back to the model. |

```json
{"type":"tool","phase":"start","id":"call_1","name":"calculator","index":0,"arguments":"{\"a\":10,\"b\":5}","result":null}
{"type":"tool","phase":"end","id":"call_1","name":"calculator","index":0,"arguments":"{\"a\":10,\"b\":5}","result":"15"}
```

`arguments` is repeated on the `end` event so a consumer that only tracks completions does not need to keep `start` state.

### `done`

Terminal event. Exactly one per successful run, and nothing is yielded after it.

| Field | Type | Meaning |
| --- | --- | --- |
| `type` | `"done"` | |
| `content` | `string` | Full text of the final assistant message (the last round's text, not all rounds concatenated). Equal to the generator's return value and to what `stream()` would have returned. |
| `tool_calls` | `int` | Number of tool calls executed during the run (the count of `phase: "end"` events). `0` for a plain answer. |

```json
{"type":"done","content":"The sum is 15.","tool_calls":1}
```

Encoding: `toJson()` uses `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`, the same flags `executeToolCallsInternal()` uses for tool results, so non-ASCII text stays readable on the wire. Newlines inside `content` are escaped by `json_encode()` (`\n`), which is what makes a value safe inside an SSE `data:` line.

## How provider chunks become events

`streamSSE()` does not parse bytes. `HttpClient::stream()` hands raw chunks to the provider's `$onChunk`, and each provider already turns them into two channels (see `OpenAICompatibleProvider::stream()`):

1. `$onToken(string $delta)` for every text delta.
2. A return value `['content' => string, 'tool_calls' => array|null]` with tool calls accumulated across deltas.

`streamSSE()` maps those two channels onto the three event types:

| Provider output | Event | Rule |
| --- | --- | --- |
| `$onToken($delta)` where `$delta` is a non-empty string | `token` | One event per callback invocation, `content = $delta`. |
| `$onToken($delta)` where `$delta` is `''`, `null`, or not a string | nothing | Dropped. `MockProvider` and `Anthropic::stream()` already skip empty content; the guard covers custom providers that do not. |
| `$onToken` not called at all in a round (tool-only round) | nothing | No `token` events for that round. |
| `tool_calls[$i]` after the provider returns | `tool` with `phase: "start"` | `id = tool_calls[$i]['id']` (or `"call_$i"` if missing), `name = tool_calls[$i]['function']['name']`, `arguments = tool_calls[$i]['function']['arguments']` (or `''`), `index = $i`, `result = null`. |
| The tool named in that call finishes executing | `tool` with `phase: "end"` | Same `id`, `name`, `index`, `arguments`; `result` is the `content` of the `role: "tool"` history message `runToolCalls()` appended for that call (same position in the batch). |
| Provider returns with no `tool_calls` | `done` | `content = response['content']`, `tool_calls` = number of `end` events yielded so far in the run. The generator then returns `content`. |
| Provider returns `tool_calls` | next round | After the `end` events, `streamSSE()` loops and calls the provider again with the tool results in history. |

Sequence for one run with a single tool round:

```
token*  tool(start) tool(end)  token*  done
```

When a round asks for several tools, the pattern is `tool(start)×N` then `tool(end)×N`, because `runToolCalls()` executes the whole batch in one call and the `end` events are read from history afterwards. Pair `start` and `end` events by `id` (or by `index` within the round), not by adjacency.

Tool results are read from the conversation history. `runToolCalls()` appends one `['role' => 'tool', 'tool_call_id' => ..., 'content' => <output>]` message per call, in call order, and that is the only place the output is recorded that survives any middleware (`Interceptor::onRunToolCalls()` is `: void`, so a return value from `runToolCalls()` would be lost behind an interceptor). `streamSSE()` snapshots `count($this->history)` before `runToolCalls()` and reads the `role === 'tool'` messages appended after it, pairing each to its call by position. This reuses the existing execution loop, including middleware and the invalid-JSON handling, without duplicating it.

Two edge cases are part of the contract:

- **Invalid arguments JSON from the model.** `executeToolCallsInternal()` writes `Error: tool 'x' received invalid arguments JSON (...)` to history without running the tool. That string is the `result` of the `end` event; the tool itself never runs.
- **Max iterations exceeded.** `AgentException` is thrown before any event of the next round is produced. Events already yielded stay yielded; no `done` is emitted. The HTTP handler must send its own error frame (see below).

## Serving the stream

The library produces the framed events; serving them is the app's job. The minimal handler is a loop over the generator:

```php
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');

foreach ($agent->streamSSE($message) as $event) {
    echo "event: {$event->type}\ndata: {$event->toJson()}\n\n";
    flush();
}
```

Setting the SSE `event:` field to the same value as the JSON `type` lets `EventSource` users use `addEventListener('token', ...)` while `fetch` users can still dispatch on `type`. On a `ProviderException` or `AgentException`, catch it outside the loop and send one non-stream error frame; the example does this with `event: error`.

## Browser consumer

```js
async function stream(prompt, { onToken, onTool, onDone, onError }) {
  const response = await fetch(`/chat?message=${encodeURIComponent(prompt)}`);
  if (!response.ok || !response.body) {
    onError(new Error(`HTTP ${response.status}`));
    return;
  }

  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';

  // One SSE frame ends with a blank line. The reader can split a frame
  // across reads, so keep the tail until the next read.
  while (true) {
    const { value, done } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });

    let boundary;
    while ((boundary = buffer.indexOf('\n\n')) !== -1) {
      const frame = buffer.slice(0, boundary);
      buffer = buffer.slice(boundary + 2);
      handle(frame);
    }
  }

  function handle(frame) {
    const data = frame.split('\n')
      .filter((line) => line.startsWith('data: '))
      .map((line) => line.slice(6))
      .join('\n');
    if (!data) return;

    const event = JSON.parse(data);
    switch (event.type) {
      case 'token': onToken(event.content); break;
      case 'tool':  onTool(event); break;       // event.phase, event.name, event.result
      case 'done':  onDone(event.content, event.tool_calls); break;
      case 'error': onError(new Error(event.message)); break;
    }
  }
}
```

A `fetch` reader is used instead of `EventSource` because `EventSource` only issues GET requests and cannot send a body; the frame parsing is the same for both.

## What does not change

- `Agent::stream(string $message, callable $onToken): string` keeps its signature, callback timing and return value.
- `examples/streaming.php` keeps its own frame format (`data: {"token": "..."}` then `data: [DONE]`). It is not migrated to this schema.
- `Provider::stream()` and `HttpClient::stream()` are unchanged. A custom provider works with `streamSSE()` as long as it implements `Provider`.
