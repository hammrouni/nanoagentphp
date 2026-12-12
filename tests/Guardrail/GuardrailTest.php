<?php

declare(strict_types=1);

namespace Tests\Guardrail;

use PHPUnit\Framework\TestCase;
use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Guardrail\Guardrail;
use NanoAgent\Guardrail\GuardResult;
use NanoAgent\Guardrail\JsonSchemaValidator;
use NanoAgent\Providers\MockProvider;

class GuardrailTest extends TestCase
{
    private function agentWithMock(array $responses): Agent
    {
        $agent = new Agent(new MockProvider($responses));
        return $agent;
    }

    private function tool(array &$calls, string $name = 'calculator', array $schema = []): Tool
    {
        return new class($calls, $name, $schema) implements Tool {
            private array $calls;
            private string $name;
            private array $schema;

            public function __construct(array &$calls, string $name, array $schema)
            {
                $this->calls = &$calls;
                $this->name = $name;
                $this->schema = $schema;
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function toArray(): array
            {
                return [
                    'type' => 'function',
                    'function' => [
                        'name' => $this->name,
                        'description' => 'test tool',
                        'parameters' => $this->schema,
                    ],
                ];
            }

            public function execute(array $args): mixed
            {
                $this->calls[] = $args;
                return 'ok';
            }
        };
    }

    public function testValidCallPassesAndToolExecutes(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
            'required' => ['a', 'b'],
        ];
        $tool = $this->tool($calls, 'calculator', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5, 'b' => 3])],
                    ],
                ],
            ],
            ['content' => 'The result is 8'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::validateArguments());

        $response = $agent->chat('Add 5 and 3');

        $this->assertSame('The result is 8', $response);
        $this->assertCount(1, $calls, 'The tool must execute for valid arguments.');
        $this->assertSame(['a' => 5, 'b' => 3], $calls[0]);
    }

    public function testMissingRequiredFieldRejectedWithFieldNamedAndToolNotExecuted(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
            'required' => ['a', 'b'],
        ];
        $tool = $this->tool($calls, 'calculator', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5])],
                    ],
                ],
            ],
            ['content' => 'Recovered after invalid arguments'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::validateArguments());

        $response = $agent->chat('Add 5 and b');

        $this->assertSame('Recovered after invalid arguments', $response);
        $this->assertCount(0, $calls, 'The tool must not execute for invalid arguments.');

        $history = $agent->getHistory();
        // The assistant message is at index 1, tool output at 2.
        // If the tool call was valid or invalid, the assistant message is always recorded.
        // For invalid args, we see 'tool' message at index 2.
        $this->assertGreaterThan(2, count($history), 'History should have user, assistant, and tool entries.');
        $this->assertSame('tool', $history[2]['role']);
        $content = json_decode($history[2]['content'], true);
        $this->assertSame('invalid_arguments', $content['code']);
        $this->assertSame('calculator', $content['tool']);
        $this->assertSame('b', $content['field']);
        $this->assertStringContainsString('missing required property b', $content['message']);
    }

    public function testWrongTypeRejectedWithFieldNamedAndToolNotExecuted(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
            'required' => ['a', 'b'],
        ];
        $tool = $this->tool($calls, 'calculator', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 'five', 'b' => 3])],
                    ],
                ],
            ],
            ['content' => 'Recovered after invalid arguments'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::validateArguments());

        $response = $agent->chat('Add five and 3');

        $this->assertCount(0, $calls, 'The tool must not execute for wrong types.');
        $history = $agent->getHistory();
        $this->assertGreaterThan(2, count($history));
        $this->assertSame('tool', $history[2]['role']);
        $content = json_decode($history[2]['content'], true);
        $this->assertSame('invalid_arguments', $content['code']);
        $this->assertSame('calculator', $content['tool']);
        $this->assertSame('a', $content['field']);
    }

    public function testDisallowedAdditionalPropertyRejectedWithFieldNamed(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer']],
            'required' => ['a'],
            'additionalProperties' => false,
        ];
        $tool = $this->tool($calls, 'calculator', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 1, 'z' => 2])],
                    ],
                ],
            ],
            ['content' => 'Recovered'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::validateArguments());

        $agent->chat('Add');
        $this->assertCount(0, $calls);
        $history = $agent->getHistory();
        $this->assertGreaterThan(2, count($history));
        $this->assertSame('tool', $history[2]['role']);
        $content = json_decode($history[2]['content'], true);
        $this->assertSame('invalid_arguments', $content['code']);
        $this->assertSame('z', $content['field']);
    }

    public function testInvalidArrayItemsRejectedWithFieldPath(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            'required' => ['items'],
        ];
        $tool = $this->tool($calls, 'collector', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'collector', 'arguments' => json_encode(['items' => [1, 'two', 3]])],
                    ],
                ],
            ],
            ['content' => 'Recovered'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::validateArguments());

        $agent->chat('Collect');
        $this->assertCount(0, $calls);
        $history = $agent->getHistory();
        $this->assertGreaterThan(2, count($history));
        $this->assertSame('tool', $history[2]['role']);
        $content = json_decode($history[2]['content'], true);
        $this->assertSame('invalid_arguments', $content['code']);
        $this->assertSame('items[1]', $content['field']);
    }

    public function testStopListedToolRefusedAndNotExecuted(): void
    {
        $calls = [];
        $tool = $this->tool($calls, 'calculator');

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5, 'b' => 3])],
                    ],
                ],
            ],
            ['content' => 'Recovered after denial'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::withStopList(['calculator']));

        $response = $agent->chat('Add 5 and 3');

        $this->assertSame('Recovered after denial', $response);
        $this->assertCount(0, $calls, 'The stop-listed tool must not execute.');

        $history = $agent->getHistory();
        $this->assertGreaterThan(2, count($history));
        $this->assertSame('tool', $history[2]['role']);
        $content = json_decode($history[2]['content'], true);
        $this->assertSame('tool_denied', $content['code']);
        $this->assertSame('calculator', $content['tool']);
        $this->assertNull($content['field'] ?? null);
        $this->assertStringContainsString('stop list', $content['message']);
    }

    public function testNoGuardExecutesSchemaInvalidCallUnchanged(): void
    {
        $calls = [];
        $schema = [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']],
            'required' => ['a', 'b'],
        ];
        $tool = $this->tool($calls, 'calculator', $schema);

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5])],
                    ],
                ],
            ],
            ['content' => 'Executed despite missing field'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        // No guard attached at all.

        $response = $agent->chat('Add 5');

        $this->assertSame('Executed despite missing field', $response);
        $this->assertCount(1, $calls, 'Without a guard, the tool executes even for schema-invalid args.');
    }

    public function testNoGuardExecutesStopListNamedCallUnchanged(): void
    {
        $calls = [];
        $tool = $this->tool($calls, 'calculator');

        $mockProvider = new MockProvider([
            [
                'content' => null,
                'tool_calls' => [
                    [
                        'id' => 'call_1',
                        'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5, 'b' => 3])],
                    ],
                ],
            ],
            ['content' => 'Executed despite stop list name'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        // No guard attached; the name 'calculator' being on a hypothetical
        // stop list has no effect.

        $response = $agent->chat('Add 5 and 3');

        $this->assertSame('Executed despite stop list name', $response);
        $this->assertCount(1, $calls);
    }

    public function testGuardrailNoneEquivalentToNoGuard(): void
    {
        $calls = [];
        $tool = $this->tool($calls, 'calculator');

        $mockProvider = new MockProvider([
            ['content' => null, 'tool_calls' => [
                ['id' => 'call_1', 'function' => ['name' => 'calculator', 'arguments' => json_encode(['a' => 5, 'b' => 3])]],
            ]],
            ['content' => 'ok'],
        ]);

        $agent = new Agent($mockProvider, '', [$tool]);
        $agent->guard(Guardrail::none());

        $response = $agent->chat('Add 5 and 3');

        $this->assertSame('ok', $response);
        $this->assertCount(1, $calls);
    }

    // --- Direct unit tests for the value objects ---

    public function testGuardrailFactories(): void
    {
        $this->assertSame([], Guardrail::none()->stopList());
        $this->assertFalse(Guardrail::none()->validatesArguments());

        $this->assertSame(['secret_tool'], Guardrail::withStopList(['secret_tool'])->stopList());
        $this->assertFalse(Guardrail::withStopList(['secret_tool'])->validatesArguments());

        $this->assertSame([], Guardrail::validateArguments()->stopList());
        $this->assertTrue(Guardrail::validateArguments()->validatesArguments());
        $this->assertTrue(Guardrail::validateArguments(false)->validatesArguments() === false);
    }

    public function testGuardResultCodesAndRendering(): void
    {
        $ok = GuardResult::ok('tool');
        $this->assertTrue($ok->isOk());
        $this->assertSame('ok', $ok->code());
        $this->assertNull($ok->field());

        $denied = GuardResult::denied('tool', 'blocked');
        $this->assertTrue($denied->isDenied());
        $this->assertSame('tool_denied', $denied->code());
        $this->assertNull($denied->field());
        $this->assertSame('blocked', $denied->message());

        $invalid = GuardResult::invalid('tool', 'a.b', 'missing required property b');
        $this->assertTrue($invalid->isInvalid());
        $this->assertSame('invalid_arguments', $invalid->code());
        $this->assertSame('a.b', $invalid->field());

        $rendered = $invalid->toResultArray();
        $this->assertSame('invalid_arguments', $rendered['code']);
        $this->assertSame('tool', $rendered['tool']);
        $this->assertSame('a.b', $rendered['field']);
        $this->assertSame('missing required property b', $rendered['message']);
    }

    public function testValidatorReturnsFieldPathForMissingRequired(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']], 'required' => ['a', 'b']];
        $result = $validator->validate('tool', [], $schema);

        $this->assertNotNull($result);
        $this->assertSame('a', $result->field());
        $this->assertSame('invalid_arguments', $result->code());
    }

    public function testValidatorReturnsFieldPathForWrongType(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']];
        $result = $validator->validate('tool', ['a' => 'not-an-int'], $schema);

        $this->assertNotNull($result);
        $this->assertSame('a', $result->field());
    }

    public function testValidatorReturnsFieldPathForDisallowedAdditionalProperty(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a'], 'additionalProperties' => false];
        $result = $validator->validate('tool', ['a' => 1, 'z' => 2], $schema);

        $this->assertNotNull($result);
        $this->assertSame('z', $result->field());
    }

    public function testValidatorReturnsFieldPathForInvalidArrayItems(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['items']];
        $result = $validator->validate('tool', ['items' => [1, 'two', 3]], $schema);

        $this->assertNotNull($result);
        $this->assertSame('items[1]', $result->field());
    }

    public function testValidatorReturnsNullForValidArguments(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']];
        $result = $validator->validate('tool', ['a' => 1], $schema);

        $this->assertNull($result);
    }

    public function testStopListAndArgumentValidationCombine(): void
    {
        $a = Guardrail::validateArguments()->alsoBlocking(['shell', 'rm']);
        $this->assertTrue($a->validatesArguments());
        $this->assertSame(['shell', 'rm'], $a->stopList());

        $b = Guardrail::withStopList(['shell'])->alsoValidating()->alsoBlocking(['shell', 'rm']);
        $this->assertTrue($b->validatesArguments());
        $this->assertSame(['shell', 'rm'], $b->stopList());

        $base = Guardrail::none();
        $base->alsoBlocking(['x']);
        $this->assertSame([], $base->stopList(), "Guardrail must stay immutable.");
    }

    public function testJsonSchemaPatternWithoutDelimitersIsApplied(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => [
            'slug' => ['type' => 'string', 'pattern' => '^[a-z]+(-[a-z]+)*$'],
            'path' => ['type' => 'string', 'pattern' => '^/docs/[a-z]+\\.md$'],
        ]];

        $this->assertNull($validator->validate('t', ['slug' => 'release-notes', 'path' => '/docs/faq.md'], $schema));

        $bad = $validator->validate('t', ['slug' => 'Release Notes'], $schema);
        $this->assertNotNull($bad);
        $this->assertSame('invalid_arguments', $bad->code());
        $this->assertSame('slug', $bad->field());

        $bad = $validator->validate('t', ['path' => '/etc/passwd'], $schema);
        $this->assertNotNull($bad);
        $this->assertSame('path', $bad->field());
    }

    public function testBrokenJsonSchemaPatternFailsClosed(): void
    {
        $validator = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'properties' => ['x' => ['type' => 'string', 'pattern' => '([unclosed']]];

        $result = $validator->validate('t', ['x' => 'anything'], $schema);
        $this->assertNotNull($result);
        $this->assertStringContainsString('could not be checked', $result->message());
    }
}