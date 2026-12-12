<?php

declare(strict_types=1);

namespace Tests;

use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Providers\MockProvider;
use NanoAgent\StreamEvent;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end proof for the example in examples/sse_framing.php.
 *
 * The PHP side runs the example's exact framing line against a real Agent with
 * a tool round and captures the raw SSE bytes. The JS side is the example's own
 * <script> block, run under Node with a stubbed fetch, so the shipped consumer
 * code (not a copy of it) parses the shipped producer's bytes.
 *
 * Skips when Node is not installed; everything it checks about the PHP side is
 * also asserted natively below.
 */
class StreamSSEExampleTest extends TestCase
{
    /**
     * @test
     */
    public function framed_bytes_from_the_example_loop_match_the_documented_sequence(): void
    {
        $bytes = $this->frameWithExampleLoop();

        $this->assertSame(
            "event: token\n"
            . "data: {\"type\":\"token\",\"content\":\"Adding \"}\n\n"
            . "event: tool\n"
            . "data: {\"type\":\"tool\",\"phase\":\"start\",\"id\":\"call_1\",\"name\":\"calculator\",\"index\":0,\"arguments\":\"{\\\"a\\\":10,\\\"b\\\":5}\",\"result\":null}\n\n"
            . "event: tool\n"
            . "data: {\"type\":\"tool\",\"phase\":\"end\",\"id\":\"call_1\",\"name\":\"calculator\",\"index\":0,\"arguments\":\"{\\\"a\\\":10,\\\"b\\\":5}\",\"result\":\"15\"}\n\n"
            . "event: token\n"
            . "data: {\"type\":\"token\",\"content\":\"the sum is 15.\"}\n\n"
            . "event: done\n"
            . "data: {\"type\":\"done\",\"content\":\"the sum is 15.\",\"tool_calls\":1}\n\n",
            $bytes
        );
    }

    /**
     * @test
     */
    public function every_frame_decodes_to_a_documented_type_with_the_documented_fields(): void
    {
        $frames = $this->parseFrames($this->frameWithExampleLoop());

        $this->assertCount(5, $frames);
        foreach ($frames as $frame) {
            $this->assertSame($frame['event'], $frame['data']['type'], 'SSE event: field equals the JSON type');
            $this->assertContains($frame['data']['type'], [StreamEvent::TYPE_TOKEN, StreamEvent::TYPE_TOOL, StreamEvent::TYPE_DONE]);
        }
        $this->assertSame(['token', 'tool', 'tool', 'token', 'done'], array_column($frames, 'event'));
        $this->assertSame(
            ['type', 'phase', 'id', 'name', 'index', 'arguments', 'result'],
            array_keys($frames[1]['data']),
            'tool fields, in order'
        );
        $this->assertSame(['type', 'content', 'tool_calls'], array_keys($frames[4]['data']), 'done fields, in order');
    }

    /**
     * @test
     */
    public function the_examples_own_javascript_dispatches_token_and_tool_events(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('Node is not installed; the JS consumer was not exercised.');
        }

        $bytes = $this->frameWithExampleLoop();
        $example = file_get_contents(__DIR__ . '/../examples/sse_framing.php');
        $this->assertStringContainsString(
            'echo "event: ' . '{$event->type}' . '\\ndata: ' . '{$event->toJson()}' . '\\n\\n";',
            $example,
            'The example frames with StreamEvent::toJson()'
        );

        // Extract the example's <script> block verbatim.
        if (!preg_match('/<script>(.*?)<\/script>/s', $example, $m)) {
            $this->fail('No <script> block found in examples/sse_framing.php');
        }
        $script = $m[1];

        // Harness: the DOM the script touches, and a fetch that returns the
        // PHP-produced bytes split across two reads to exercise the buffering.
        $harness = <<<'JS'
const phpBytes = Buffer.from(process.argv[2], 'base64');
const split = Math.floor(phpBytes.length * 0.6) + 7; // cut mid-frame on purpose
const chunks = [phpBytes.subarray(0, split), phpBytes.subarray(split)];

const logs = [];
const makeEl = () => ({ innerHTML: '', innerText: '', value: '', disabled: false, scrollTop: 0, scrollHeight: 0,
  addEventListener() {}, focus() {} });
const els = { eventLog: makeEl(), outputContent: makeEl(), status: makeEl(), userInput: makeEl(), sendBtn: makeEl() };
global.document = { getElementById: (id) => els[id] };

// A web Response whose body is a ReadableStream, like a browser fetch gives you.
// The bytes arrive in two reads, split in the middle of a frame.
global.fetch = async () => new Response(new ReadableStream({
  start(controller) {
    const encoder = new TextEncoder();
    controller.enqueue(chunks[0]);
    controller.enqueue(chunks[1]);
    controller.close();
  }
}));

// Record logEvent output. logEvent() does `log.innerHTML += line`, so each
// write carries the whole log; keep only the newly appended line.
const origGet = global.document.getElementById;
global.document.getElementById = (id) => id === 'eventLog'
  ? { ...els.eventLog, set innerHTML(v) { logs.push(v.slice(els.eventLog.innerHTML.length)); els.eventLog.innerHTML = v; }, get innerHTML() { return els.eventLog.innerHTML; }, scrollTop: 0, scrollHeight: 0 }
  : origGet(id);
JS;

        $driver = <<<'JS'
(async () => {
  els.userInput.value = 'Add 10 and 5';
  await sendSSEStream();
  const types = logs.filter((html) => html !== '').map((html) => {
    const m = /\[(TOKEN|TOOL START|TOOL END|DONE|ERROR)\]/.exec(html);
    return m ? m[1] : 'OTHER:' + html;
  });
  const toolEnd = logs.find((h) => h.startsWith('<div class=\"event-tool-end\">[TOOL END]'));
  process.stdout.write(JSON.stringify({ types, status: els.status.innerText, output: els.outputContent.innerText, toolEnd }));
})();
JS;

        $js = $harness . "\n" . $script . "\n" . $driver;
        $tmp = tempnam(sys_get_temp_dir(), 'sse_consumer_');
        file_put_contents($tmp, $js);
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([$node, $tmp, base64_encode($bytes)], $spec, $pipes, null, null, ['binary' => true]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        $exit = proc_close($proc);
        unlink($tmp);

        $this->assertSame(0, $exit, "node exit $exit\nstdout: $stdout\nstderr: $stderr");
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['TOKEN', 'TOOL START', 'TOOL END', 'TOKEN', 'DONE'], $result['types'], 'The example JS received token and both tool phases, in order, from bytes split across reads');
        $this->assertSame('Completed', $result['status']);
        $this->assertSame('the sum is 15.', $result['output'], 'done.content replaces the accumulated tokens as the visible output');
        $this->assertStringContainsString('[TOOL END] calculator -> 15', (string) $result['toolEnd'], 'The end event carried name and result to the log');
    }

    /**
     * Run the example's framing loop against a real Agent (mock provider,
     * one tool round) with output buffering, and return the raw bytes.
     */
    private function frameWithExampleLoop(): string
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'calculator'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'calculator']]; }
            public function execute(array $args): mixed { return (string) ($args['a'] + $args['b']); }
        };
        $agent = new Agent(new MockProvider([
            ['content' => 'Adding ', 'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'calculator', 'arguments' => '{"a":10,"b":5}']]]],
            ['content' => 'the sum is 15.'],
        ]), '', [$tool]);

        ob_start();
        // The exact line from examples/sse_framing.php:
        foreach ($agent->streamSSE('Add 10 and 5') as $event) {
            echo "event: {$event->type}\ndata: {$event->toJson()}\n\n";
        }
        return (string) ob_get_clean();
    }

    /**
     * @return array<int, array{event: string, data: array<string, mixed>}>
     */
    private function parseFrames(string $bytes): array
    {
        $frames = [];
        foreach (array_filter(explode("\n\n", $bytes)) as $raw) {
            $event = null;
            $data = null;
            foreach (explode("\n", $raw) as $line) {
                if (str_starts_with($line, 'event: ')) {
                    $event = substr($line, 7);
                } elseif (str_starts_with($line, 'data: ')) {
                    $data = json_decode(substr($line, 6), true, 512, JSON_THROW_ON_ERROR);
                }
            }
            $frames[] = ['event' => $event, 'data' => $data];
        }
        return $frames;
    }
}
