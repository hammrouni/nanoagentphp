<?php

declare(strict_types=1);

namespace Tests;

use NanoAgent\Agent;
use NanoAgent\Contracts\Interceptor;
use NanoAgent\Contracts\Provider;
use NanoAgent\Contracts\Tool;
use NanoAgent\Exceptions\AgentException;
use NanoAgent\Exceptions\ProviderException;
use NanoAgent\Providers\MockProvider;
use NanoAgent\StreamEvent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Agent::streamSSE() against the contract in docs/sse-framing.md:
 * exactly three event types (token, tool, done), each with the documented
 * fields, in the documented order, and stream() left untouched.
 */
class StreamSSETest extends TestCase
{
    private const ALLOWED_TYPES = [StreamEvent::TYPE_TOKEN, StreamEvent::TYPE_TOOL, StreamEvent::TYPE_DONE];

    /** @var array<int, array<string, mixed>> */
    private array $captured = [];

    /**
     * Collect every event a run yields as its wire (array) form, and keep the
     * generator so the test can also assert on its return value.
     *
     * @return array{events: array<int, array<string, mixed>>, types: string[], return: string}
     */
    private function collect(Agent $agent, string $message): array
    {
        $events = [];
        $generator = $agent->streamSSE($message);
        foreach ($generator as $event) {
            $this->assertInstanceOf(StreamEvent::class, $event, 'streamSSE() must yield StreamEvent objects, got ' . get_debug_type($event));
            $events[] = $event->toArray();
        }
        return [
            'events' => $events,
            'types' => array_column($events, 'type'),
            'return' => $generator->getReturn(),
        ];
    }

    private function assertOnlyDocumentedTypes(array $types): void
    {
        $foreign = array_diff($types, self::ALLOWED_TYPES);
        $this->assertSame([], array_values($foreign), 'Undocumented event type(s) emitted: ' . implode(', ', $foreign));
    }

    /** A provider that calls $onToken with the given values, in order, and returns $response. */
    private function tokenizingProvider(array $tokenCallbacks, array $response): Provider
    {
        return new class($tokenCallbacks, $response) implements Provider {
            public function __construct(private array $tokenCallbacks, private array $response) {}
            public function send(array $messages, array $tools = []): array { return $this->response; }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                foreach ($this->tokenCallbacks as $token) {
                    $onToken($token);
                }
                return $this->response;
            }
        };
    }

    private function injectProvider(Agent $agent, Provider $provider): void
    {
        $reflector = new ReflectionClass($agent);
        $property = $reflector->getProperty('provider');
        $property->setAccessible(true);
        $property->setValue($agent, $provider);
    }

    // ----------------------------------------------------------------
    // Schema
    // ----------------------------------------------------------------

    /**
     * @test
     */
    public function token_event_has_exactly_type_and_content(): void
    {
        $event = StreamEvent::token('The sum is ');

        $this->assertSame(['type' => 'token', 'content' => 'The sum is '], $event->toArray());
        $this->assertSame('{"type":"token","content":"The sum is "}', $event->toJson());
    }

    /**
     * @test
     */
    public function tool_event_has_the_documented_fields_in_the_documented_order(): void
    {
        $start = StreamEvent::tool(StreamEvent::PHASE_START, 'call_1', 'calculator', 0, '{"a":10,"b":5}', null);
        $end   = StreamEvent::tool(StreamEvent::PHASE_END,   'call_1', 'calculator', 0, '{"a":10,"b":5}', '15');

        $this->assertSame(
            ['type' => 'tool', 'phase' => 'start', 'id' => 'call_1', 'name' => 'calculator', 'index' => 0, 'arguments' => '{"a":10,"b":5}', 'result' => null],
            $start->toArray()
        );
        $this->assertSame(
            ['type' => 'tool', 'phase' => 'end', 'id' => 'call_1', 'name' => 'calculator', 'index' => 0, 'arguments' => '{"a":10,"b":5}', 'result' => '15'],
            $end->toArray()
        );
        $this->assertSame(
            '{"type":"tool","phase":"start","id":"call_1","name":"calculator","index":0,"arguments":"{\"a\":10,\"b\":5}","result":null}',
            $start->toJson()
        );
    }

    /**
     * @test
     */
    public function done_event_has_exactly_type_content_and_tool_calls(): void
    {
        $event = StreamEvent::done('The sum is 15.', 1);

        $this->assertSame(['type' => 'done', 'content' => 'The sum is 15.', 'tool_calls' => 1], $event->toArray());
        $this->assertSame('{"type":"done","content":"The sum is 15.","tool_calls":1}', $event->toJson());
    }

    /**
     * @test
     */
    public function json_keeps_unicode_and_slashes_readable_and_escapes_newlines(): void
    {
        $event = StreamEvent::token("héllo / wörld\nnext line");

        $json = $event->toJson();

        $this->assertSame('{"type":"token","content":"héllo / wörld\nnext line"}', $json);
        $this->assertStringContainsString('héllo', $json, 'Non-ASCII must not become \uXXXX');
        $this->assertStringContainsString('/', $json, 'Slashes must not become \/');
        $this->assertStringContainsString('\n', $json, 'Newline must be escaped so the value stays on one SSE data line');
        $this->assertSame("héllo / wörld\nnext line", json_decode($json, true)['content']);
    }

    // ----------------------------------------------------------------
    // Mapping: provider chunks -> events
    // ----------------------------------------------------------------

    /**
     * @test
     */
    public function a_plain_answer_yields_one_token_per_delta_then_done(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, $this->tokenizingProvider(['Hello', ' ', 'SSE'], ['content' => 'Hello SSE']));

        $run = $this->collect($agent, 'Hi');

        $this->assertSame(
            [
                ['type' => 'token', 'content' => 'Hello'],
                ['type' => 'token', 'content' => ' '],
                ['type' => 'token', 'content' => 'SSE'],
                ['type' => 'done', 'content' => 'Hello SSE', 'tool_calls' => 0],
            ],
            $run['events']
        );
        $this->assertSame('Hello SSE', $run['return'], 'Generator returns the final text, like stream()');
        $this->assertSame('Hello SSE', implode('', array_column(array_slice($run['events'], 0, 3), 'content')), 'Concatenated tokens equal done.content');
    }

    /**
     * @test
     */
    public function empty_null_and_non_string_deltas_are_dropped(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, $this->tokenizingProvider(['', null, 42, 'kept', ''], ['content' => 'kept']));

        $run = $this->collect($agent, 'Hi');

        $this->assertSame(['token', 'done'], $run['types']);
        $this->assertSame('kept', $run['events'][0]['content']);
    }

    /**
     * @test
     */
    public function a_tool_round_yields_start_end_then_the_next_rounds_tokens_then_done(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'calculator'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'calculator']]; }
            public function execute(array $args): mixed { return (string) ($args['a'] + $args['b']); }
        };
        $mockProvider = new MockProvider([
            ['content' => null, 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'calculator', 'arguments' => '{"a":10,"b":5}']]]],
            ['content' => 'The sum is 15'],
        ]);
        $agent = new Agent($mockProvider, '', [$tool]);

        $run = $this->collect($agent, 'Add 10 and 5');

        $this->assertSame(
            [
                ['type' => 'tool', 'phase' => 'start', 'id' => 'call_1', 'name' => 'calculator', 'index' => 0, 'arguments' => '{"a":10,"b":5}', 'result' => null],
                ['type' => 'tool', 'phase' => 'end',   'id' => 'call_1', 'name' => 'calculator', 'index' => 0, 'arguments' => '{"a":10,"b":5}', 'result' => '15'],
                ['type' => 'token', 'content' => 'The sum is 15'],
                ['type' => 'done', 'content' => 'The sum is 15', 'tool_calls' => 1],
            ],
            $run['events']
        );
        $this->assertSame('The sum is 15', $run['return']);
    }

    /**
     * @test
     */
    public function several_tools_in_one_round_yield_all_starts_then_all_ends_paired_by_id(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, new MockProvider([
            ['content' => null, 'tool_calls' => [
                ['id' => 'call_a', 'function' => ['name' => 'alpha', 'arguments' => '{}']],
                ['id' => 'call_b', 'function' => ['name' => 'beta',  'arguments' => '{}']],
            ]],
            ['content' => 'done'],
        ]));
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'alpha'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'alpha']]; }
            public function execute(array $args): mixed { return 'A'; }
        });
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'beta'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'beta']]; }
            public function execute(array $args): mixed { return 'B'; }
        });

        $run = $this->collect($agent, 'run both');

        $tools = array_filter($run['events'], fn($e) => $e['type'] === 'tool');
        $this->assertSame(
            [
                ['call_a', 'alpha', 0, 'start', null],
                ['call_b', 'beta',  1, 'start', null],
                ['call_a', 'alpha', 0, 'end',   'A'],
                ['call_b', 'beta',  1, 'end',   'B'],
            ],
            array_map(fn($e) => [$e['id'], $e['name'], $e['index'], $e['phase'], $e['result']], $tools)
        );
        $this->assertSame('done', $run['types'][count($run['types']) - 1]);
        $this->assertSame(2, $run['events'][count($run['events']) - 1]['tool_calls'], 'tool_calls counts end events');
    }

    /**
     * @test
     */
    public function non_string_result_is_json_encoded_and_a_thrown_tool_becomes_an_error_result(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, new MockProvider([
            ['content' => null, 'tool_calls' => [
                ['id' => 'c1', 'function' => ['name' => 'object_tool', 'arguments' => '{}']],
                ['id' => 'c2', 'function' => ['name' => 'throwing_tool', 'arguments' => '{}']],
            ]],
            ['content' => 'ok'],
        ]));
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'object_tool'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'object_tool']]; }
            public function execute(array $args): mixed { return ['sum' => 15, 'path' => 'a/b']; }
        });
        $agent->registerTool(new class implements Tool {
            public function getName(): string { return 'throwing_tool'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'throwing_tool']]; }
            public function execute(array $args): mixed { throw new \RuntimeException('boom'); }
        });

        $run = $this->collect($agent, 'run both');

        $ends = array_values(array_filter($run['events'], fn($e) => $e['type'] === 'tool' && $e['phase'] === 'end'));
        $this->assertSame('{"sum":15,"path":"a/b"}', $ends[0]['result'], 'Non-string result is JSON-encoded with the same flags as the tool loop');
        $this->assertSame('Error executing tool: boom', $ends[1]['result'], 'A thrown tool is reported as a result string, the same one fed back to the model');
    }

    /**
     * @test
     */
    public function invalid_arguments_unknown_tool_and_missing_id_follow_the_tool_loop_rules(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, new MockProvider([
            ['content' => null, 'tool_calls' => [
                ['id' => 'c1', 'function' => ['name' => 'calculator', 'arguments' => '{not json']],
                ['id' => 'c2', 'function' => ['name' => 'no_such_tool', 'arguments' => '{}']],
                ['function' => ['name' => 'calculator']],
            ]],
            ['content' => 'ok'],
        ]));
        $agent->registerTool(new class implements Tool {
            public int $calls = 0;
            public function getName(): string { return 'calculator'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'calculator']]; }
            public function execute(array $args): mixed { $this->calls++; return (string) ($args['a'] + $args['b']); }
        });

        $run = $this->collect($agent, 'x');

        $events = $run['events'];
        $this->assertStringStartsWith("Error: tool 'calculator' received invalid arguments JSON", $events[3]['result'], 'Invalid JSON is reported, not executed');
        $this->assertSame('Tool not found: no_such_tool', $events[4]['result']);
        // A missing arguments string becomes '' on the event, and '' is not valid
        // JSON, so the shared loop reports it instead of running the tool.
        $this->assertSame("Error: tool 'calculator' received invalid arguments JSON (Syntax error): ", $events[5]['result']);
        $this->assertSame('call_2', $events[2]['id'], 'Missing id falls back to call_<index>');
        $this->assertSame('call_2', $events[5]['id']);
        $this->assertSame('call_2', $agent->getHistory()[4]['tool_call_id'], 'The fallback id is also what the tool row in history carries');
        $this->assertSame('', $events[2]['arguments'], 'Missing arguments become an empty string');
        $this->assertSame('{}', $events[4]['arguments']);
        $this->assertSame(['start', 'start', 'start', 'end', 'end', 'end'], array_column(array_slice($events, 0, 6), 'phase'));
        $this->assertSame(['tool', 'tool', 'tool', 'tool', 'tool', 'tool', 'token', 'done'], $run['types']);
        $this->assertSame(3, $events[7]['tool_calls']);
    }

    /**
     * @test
     */
    public function tool_only_round_emits_no_token_events(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'noop']]; }
            public function execute(array $args): mixed { return 'ok'; }
        };
        $agent = new Agent(new MockProvider([
            ['content' => null, 'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'noop', 'arguments' => '{}']]]],
            ['content' => 'final'],
        ]), '', [$tool]);

        $run = $this->collect($agent, 'x');

        $this->assertSame(['tool', 'tool', 'token', 'done'], $run['types']);
    }

    /**
     * @test
     */
    public function events_are_streamed_not_buffered_until_the_end(): void
    {
        // The tool must not have run yet when the start event is received,
        // and must have run when the end event is received.
        $tool = new class implements Tool {
            public int $calls = 0;
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'noop']]; }
            public function execute(array $args): mixed { $this->calls++; return 'ok'; }
        };
        $agent = new Agent(new MockProvider([
            ['content' => null, 'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'noop', 'arguments' => '{}']]]],
            ['content' => 'final'],
        ]), '', [$tool]);

        $seen = [];
        foreach ($agent->streamSSE('x') as $event) {
            $seen[] = $event->type . ($event->type === 'tool' ? ':' . $event->data['phase'] : '') . "@calls={$tool->calls}";
            if ($event->type === 'done') {
                break;
            }
        }

        $this->assertSame(['tool:start@calls=0', 'tool:end@calls=1', 'token@calls=1', 'done@calls=1'], $seen);
    }

    // ----------------------------------------------------------------
    // Errors
    // ----------------------------------------------------------------

    /**
     * @test
     */
    public function a_provider_failure_throws_the_same_exception_stream_throws_and_emits_no_error_event(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, new class implements Provider {
            public function send(array $messages, array $tools = []): array { return []; }
            public function stream(array $messages, callable $onToken, array $tools = []): array
            {
                throw new ProviderException('API failure');
            }
        });

        $yielded = [];
        try {
            foreach ($agent->streamSSE('Hi') as $event) {
                $yielded[] = $event->toArray();
            }
            $this->fail('ProviderException was not thrown');
        } catch (ProviderException $e) {
            $this->assertSame('API failure', $e->getMessage());
        }
        $this->assertSame([], $yielded, 'Nothing is yielded before the provider fails');
    }

    /**
     * @test
     */
    public function exceeding_max_iterations_throws_after_the_events_already_produced_without_a_done(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'noop']]; }
            public function execute(array $args): mixed { return 'ok'; }
        };
        $loop = ['content' => null, 'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'noop', 'arguments' => '{}']]]];
        $agent = new Agent(new MockProvider(array_fill(0, 50, $loop)), '', [$tool]);
        $agent->setMaxIterations(2);
        
        $types = [];
        try {
            foreach ($agent->streamSSE('Loop forever') as $event) {
                $types[] = $event->type . ':' . ($event->data['phase'] ?? '');
            }
            $this->fail('AgentException was not thrown');
        } catch (AgentException $e) {
            $this->assertStringContainsString('Exceeded maximum tool-call iterations', $e->getMessage());
        }

        // Two full rounds made it out; the third round's cap check threw before anything else.
        $this->assertSame(['tool:start', 'tool:end', 'tool:start', 'tool:end'], $types);
        $this->assertNotContains('done:', $types);
    }

    // ----------------------------------------------------------------
    // Parity with stream()
    // ----------------------------------------------------------------

    /**
     * @test
     */
    public function stream_sse_leaves_the_same_history_as_stream(): void
    {
        $responses = fn() => [
            ['content' => null, 'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'calculator', 'arguments' => '{"a":5,"b":3}']]]],
            ['content' => 'The result is 8'],
        ];
        $tool = new class implements Tool {
            public function getName(): string { return 'calculator'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'calculator']]; }
            public function execute(array $args): mixed { return (string) ($args['a'] + $args['b']); }
        };

        $viaStream = new Agent(new MockProvider($responses()), '', [$tool]);
        $streamResult = $viaStream->stream('Add 5 and 3', function () {});

        $viaSSE = new Agent(new MockProvider($responses()), '', [$tool]);
        $run = $this->collect($viaSSE, 'Add 5 and 3');

        $this->assertSame($streamResult, $run['return']);
        $this->assertSame($viaStream->getHistory(), $viaSSE->getHistory(), 'streamSSE() records the same conversation as stream()');
        $this->assertSame('8', $viaSSE->getHistory()[2]['content']);
    }

    /**
     * @test
     */
    public function tool_call_middleware_runs_for_stream_sse(): void
    {
        $toolCallsSeen = [];
        $interceptor = new class($toolCallsSeen) implements Interceptor {
            public array $seen;
            public function __construct(array &$seen) { $this->seen = &$seen; }
            public function onSend(array $messages, array $tools, callable $next): array { return $next(); }
            public function onStream(array $messages, callable $onToken, array $tools, callable $next): array { return $next(); }
            public function onRunToolCalls(array $toolCalls, callable $next): void
            {
                foreach ($toolCalls as $call) {
                    $this->seen[] = $call['function']['name'];
                }
                $next();
            }
        };
        $tool = new class implements Tool {
            public function getName(): string { return 'calculator'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'calculator']]; }
            public function execute(array $args): mixed { return 'ok'; }
        };
        $agent = new Agent(new MockProvider([
            ['content' => null, 'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'calculator', 'arguments' => '{}']]]],
            ['content' => 'done'],
        ]), '', [$tool]);
        $agent->middleware($interceptor);

        $run = $this->collect($agent, 'x');

        $this->assertSame(['calculator'], $toolCallsSeen, 'onRunToolCalls middleware must see the call, which the shared runToolCalls() guarantees');
        $this->assertSame('ok', $run['events'][1]['result']);
    }

    /**
     * @test
     */
    public function stream_is_unchanged_and_still_uses_the_callback(): void
    {
        $agent = new Agent();
        $this->injectProvider($agent, $this->tokenizingProvider(['Hello', ' SSE'], ['content' => 'Hello SSE']));

        $tokens = [];
        $result = $agent->stream('Hi', function ($token) use (&$tokens) { $tokens[] = $token; });

        $this->assertSame('Hello SSE', $result);
        $this->assertSame(['Hello', ' SSE'], $tokens);

        // stream()'s signature is the one the doc promises is unchanged.
        $stream = (new ReflectionClass(Agent::class))->getMethod('stream');
        $this->assertTrue($stream->isPublic());
        $this->assertSame(
            [['name' => 'message', 'type' => 'string'], ['name' => 'onToken', 'type' => 'callable']],
            array_map(fn($p) => ['name' => $p->getName(), 'type' => (string) $p->getType()], $stream->getParameters())
        );
        $this->assertSame('string', (string) $stream->getReturnType());
    }
}
