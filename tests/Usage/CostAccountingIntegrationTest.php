<?php

declare(strict_types=1);

namespace Tests\Usage;

use NanoAgent\Agent;
use NanoAgent\Contracts\Tool;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Providers\OpenAI;
use NanoAgent\Providers\Anthropic;
use NanoAgent\Usage\RateTable;
use NanoAgent\Usage\UsageEntry;
use PHPUnit\Framework\TestCase;
use Tests\RequestCapturingHttpClient;
use Tests\SseEmittingHttpClient;

/**
 * End-to-end cost accounting through the real Agent: provider response -> usage
 * entry -> activity log -> session roll-up.
 */
class CostAccountingIntegrationTest extends TestCase
{
    /** A MockProvider subclass that reports a model, like the real providers do. */
    private function providerWithModel(array $responses, string $model): MockProvider
    {
        return new class($responses, $model) extends MockProvider {
            public string $model;
            public function __construct(array $responses, string $model)
            {
                parent::__construct($responses);
                $this->model = $model;
            }
        };
    }

    private function injectClient(object $provider, \NanoAgent\Utils\HttpClient $client): void
    {
        $reflector = new \ReflectionClass($provider);
        $property = $reflector->getProperty('client');
        $property->setAccessible(true);
        $property->setValue($provider, $client);
    }

    // ------------------------------------------------------------------
    // Accumulation across turns
    // ------------------------------------------------------------------

    public function testUsageAccumulatesAcrossTurns(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150]],
            ['content' => 'b', 'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 80, 'total_tokens' => 280]],
            ['content' => 'c', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
        ], 'test_model');

        $agent = new Agent($provider);

        $agent->chat('1');
        $agent->chat('2');
        $agent->chat('3');

        $usage = $agent->usage();
        $this->assertSame(310, $usage->inputTokens);
        $this->assertSame(135, $usage->outputTokens);
        $this->assertSame(445, $usage->totalTokens);
    }

    public function testUsageStartsAtZeroBeforeAnyTurn(): void
    {
        $agent = new Agent(new MockProvider());

        $this->assertSame(0, $agent->usage()->inputTokens);
        $this->assertSame(0, $agent->usage()->outputTokens);
        $this->assertSame(0, $agent->usage()->totalTokens);
        $this->assertSame(0.0, $agent->usage()->estimatedCost);
    }

    public function testEveryProviderResponseInAToolLoopIsCounted(): void
    {
        $tool = new class implements Tool {
            public function getName(): string { return 'noop'; }
            public function toArray(): array { return ['name' => 'noop']; }
            public function execute(array $args): mixed { return 'ok'; }
        };

        $toolCall = [
            'content' => null,
            'tool_calls' => [['id' => 'c1', 'function' => ['name' => 'noop', 'arguments' => '{}']]],
            'usage' => ['prompt_tokens' => 60, 'completion_tokens' => 40, 'total_tokens' => 100],
        ];

        $provider = $this->providerWithModel([
            $toolCall,
            $toolCall,
            ['content' => 'done', 'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 20, 'total_tokens' => 50]],
        ], 'm');

        $agent = new Agent($provider, '', [$tool]);
        $agent->chat('go');

        // Three provider responses inside one chat() call.
        $this->assertSame(150, $agent->usage()->inputTokens);
        $this->assertSame(100, $agent->usage()->outputTokens);
        $this->assertSame(250, $agent->usage()->totalTokens);
    }

    public function testStreamAlsoAccumulates(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'x', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
            ['content' => 'y', 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 10, 'total_tokens' => 30]],
        ], 'm');

        $agent = new Agent($provider);
        $agent->stream('1', function () {});
        $agent->stream('2', function () {});

        $this->assertSame(30, $agent->usage()->inputTokens);
        $this->assertSame(15, $agent->usage()->outputTokens);
        $this->assertSame(45, $agent->usage()->totalTokens);
    }

    // ------------------------------------------------------------------
    // Missing-usage tolerance
    // ------------------------------------------------------------------

    public function testProviderWithoutUsageYieldsZeroNotError(): void
    {
        $provider = new MockProvider([
            ['content' => 'no usage here'],
            ['content' => 'neither here'],
        ]);

        $agent = new Agent($provider);

        $this->assertSame('no usage here', $agent->chat('a'));
        $this->assertSame('neither here', $agent->chat('b'));

        $this->assertSame(0, $agent->usage()->inputTokens);
        $this->assertSame(0, $agent->usage()->outputTokens);
        $this->assertSame(0, $agent->usage()->totalTokens);
        $this->assertSame(0.0, $agent->usage()->estimatedCost);
    }

    public function testPartiallyPopulatedUsageAccountsOnlyWhatIsPresent(): void
    {
        // Only prompt_tokens supplied: completion and total must not be fabricated
        // beyond deriving total from the parts that exist.
        $provider = new MockProvider([
            ['content' => 'x', 'usage' => ['prompt_tokens' => 40]],
        ]);
        $agent = new Agent($provider);
        $agent->chat('a');

        $this->assertSame(40, $agent->usage()->inputTokens);
        $this->assertSame(0, $agent->usage()->outputTokens);
        $this->assertSame(40, $agent->usage()->totalTokens);
    }

    public function testAnthropicShapeUsageIsNormalized(): void
    {
        $provider = new MockProvider([
            ['content' => 'x', 'usage' => ['input_tokens' => 300, 'output_tokens' => 100]],
        ]);
        $agent = new Agent($provider);
        $agent->chat('a');

        $this->assertSame(300, $agent->usage()->inputTokens);
        $this->assertSame(100, $agent->usage()->outputTokens);
        $this->assertSame(400, $agent->usage()->totalTokens);
    }

    public function testMalformedUsageIsTreatedAsMissing(): void
    {
        $provider = new MockProvider([
            ['content' => 'x', 'usage' => 'garbage'],
            ['content' => 'y', 'usage' => ['prompt_tokens' => 'abc', 'completion_tokens' => null]],
        ]);
        $agent = new Agent($provider);
        $agent->chat('a');
        $agent->chat('b');

        $this->assertSame(0, $agent->usage()->inputTokens);
        $this->assertSame(0, $agent->usage()->outputTokens);
        $this->assertSame(0, $agent->usage()->totalTokens);
    }

    public function testNumericStringTokenCountsAreAccepted(): void
    {
        $provider = new MockProvider([
            ['content' => 'x', 'usage' => ['prompt_tokens' => '12', 'completion_tokens' => '7', 'total_tokens' => '19']],
        ]);
        $agent = new Agent($provider);
        $agent->chat('a');

        $this->assertSame(12, $agent->usage()->inputTokens);
        $this->assertSame(7, $agent->usage()->outputTokens);
        $this->assertSame(19, $agent->usage()->totalTokens);
    }

    public function testVendorTotalIsKeptEvenWhenItDiffersFromParts(): void
    {
        // Some providers include cached/reasoning tokens in total_tokens; the vendor
        // number must win over our own prompt+completion arithmetic.
        $provider = new MockProvider([
            ['content' => 'x', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 175]],
        ]);
        $agent = new Agent($provider);
        $agent->chat('a');

        $this->assertSame(175, $agent->usage()->totalTokens);
    }

    // ------------------------------------------------------------------
    // Roll-up math with cost
    // ------------------------------------------------------------------

    public function testEstimatedCostUsesRateTableAndSums(): void
    {
        // $0.01 per 1K input, $0.02 per 1K output.
        $rates = new RateTable(['test_model' => ['input' => 0.01, 'output' => 0.02]]);

        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500]],
            ['content' => 'b', 'usage' => ['prompt_tokens' => 2000, 'completion_tokens' => 1000, 'total_tokens' => 3000]],
        ], 'test_model');

        $agent = new Agent($provider, '', [], $rates);
        $agent->chat('1');
        $agent->chat('2');

        // turn 1: 1*0.01 + 0.5*0.02 = 0.02 ; turn 2: 2*0.01 + 1*0.02 = 0.04
        $this->assertEqualsWithDelta(0.06, $agent->usage()->estimatedCost, 1e-9);
        $this->assertSame(4500, $agent->usage()->totalTokens);
    }

    public function testUnknownModelCostsZeroButTokensStillCount(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000]],
        ], 'totally-unknown-model');

        $agent = new Agent($provider);
        $agent->chat('1');

        $this->assertSame(2000, $agent->usage()->totalTokens);
        $this->assertSame(0.0, $agent->usage()->estimatedCost);
    }

    public function testBuiltInDefaultRateAppliesToKnownModel(): void
    {
        // gpt-4o defaults: $0.0025/1K in, $0.01/1K out.
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000]],
        ], 'gpt-4o');

        $agent = new Agent($provider);
        $agent->chat('1');

        $this->assertEqualsWithDelta(0.0125, $agent->usage()->estimatedCost, 1e-9);
    }

    public function testRateTableCanBeEditedAtRuntimeAndAffectsLaterTurns(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 0, 'total_tokens' => 1000]],
            ['content' => 'b', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 0, 'total_tokens' => 1000]],
        ], 'custom');

        $agent = new Agent($provider);
        $agent->chat('1');
        $this->assertSame(0.0, $agent->usage()->estimatedCost);

        $agent->rateTable()->setRate('custom', 1.0, 0.0);
        $agent->chat('2');

        // Only the second turn is priced.
        $this->assertEqualsWithDelta(1.0, $agent->usage()->estimatedCost, 1e-9);
    }

    public function testEmptyRateTableDisablesCost(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000]],
        ], 'gpt-4o');

        $agent = new Agent($provider, '', [], new RateTable([]));
        $agent->chat('1');

        $this->assertSame(2000, $agent->usage()->totalTokens);
        $this->assertSame(0.0, $agent->usage()->estimatedCost);
    }

    public function testResetUsageZeroesTotals(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
            ['content' => 'b', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
        ], 'm');

        $agent = new Agent($provider);
        $agent->chat('1');
        $this->assertSame(15, $agent->usage()->totalTokens);

        $agent->resetUsage();
        $this->assertSame(0, $agent->usage()->totalTokens);

        $agent->chat('2');
        $this->assertSame(15, $agent->usage()->totalTokens);
    }

    // ------------------------------------------------------------------
    // ActivityLogger integration
    // ------------------------------------------------------------------

    public function testEachTurnLogsAUsageEntryToActivityLogger(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150]],
            ['content' => 'b'],
        ], 'test_model');

        $agent = new Agent($provider);
        $agent->enableActivityLogging();

        $agent->chat('1');
        $agent->chat('2');

        $logs = $agent->getActivityLog();
        $usageMessages = array_values(array_filter($logs, fn($m) => str_starts_with($m, '💰 Usage:')));

        $this->assertCount(2, $usageMessages);
        $this->assertStringContainsString('100 in / 50 out / 150 total tokens', $usageMessages[0]);
        $this->assertStringContainsString('on test_model', $usageMessages[0]);
        $this->assertStringContainsString('0 in / 0 out / 0 total tokens', $usageMessages[1]);
    }

    public function testGetActivityEventsReturnsStructuredEventsInOrder(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
        ], 'test_model');

        $agent = new Agent($provider);
        $this->assertSame([], $agent->getActivityEvents(), 'empty while activity logging is off');

        $agent->enableActivityLogging();
        $agent->chat('hello');

        $events = $agent->getActivityEvents();
        $names = array_column($events, 'event');
        $this->assertSame(['message.user', 'request.start', 'request.end', 'usage'], $names);
        $this->assertSame('hello', $events[0]['data']);
        $this->assertInstanceOf(UsageEntry::class, $events[3]['data']);
        $this->assertSame(15, $events[3]['data']->totalTokens);
        $this->assertIsFloat($events[0]['timestamp']);
    }

    public function testUsageEventCarriesStructuredEntry(): void
    {
        $provider = $this->providerWithModel([
            ['content' => 'a', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150]],
        ], 'test_model');

        $agent = new Agent($provider);
        $logger = new \NanoAgent\Events\ActivityLogger();
        $agent->setEventHandler($logger);

        $agent->chat('1');

        $usageLogs = array_values(array_filter($logger->getLogs(), fn($l) => $l['event'] === 'usage'));
        $this->assertCount(1, $usageLogs);

        $entry = $usageLogs[0]['data'];
        $this->assertInstanceOf(UsageEntry::class, $entry);
        $this->assertSame(100, $entry->promptTokens);
        $this->assertSame(50, $entry->completionTokens);
        $this->assertSame(150, $entry->totalTokens);
        $this->assertSame('test_model', $entry->model);
        $this->assertSame('MockProvider', $entry->provider);
        $this->assertGreaterThan(0.0, $entry->timestamp);
    }

    public function testCustomEventHandlerReceivesUsageEvents(): void
    {
        $provider = new MockProvider([['content' => 'a', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3]]]);
        $agent = new Agent($provider);

        $events = [];
        $agent->setEventHandler(function (string $event, mixed $data) use (&$events): void {
            $events[] = [$event, $data];
        });
        $agent->chat('1');

        $usage = array_values(array_filter($events, fn($e) => $e[0] === 'usage'));
        $this->assertCount(1, $usage);
        $this->assertInstanceOf(UsageEntry::class, $usage[0][1]);
        $this->assertSame(3, $usage[0][1]->totalTokens);
    }

    // ------------------------------------------------------------------
    // Provider layer extracts real vendor payloads
    // ------------------------------------------------------------------

    public function testOpenAiCompatibleProviderSurfacesUsageFromApiResponse(): void
    {
        $provider = new OpenAI('key', 'gpt-4o');
        $this->injectClient($provider, new RequestCapturingHttpClient([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 22, 'total_tokens' => 33],
        ]));

        $response = $provider->send([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame(
            ['prompt_tokens' => 11, 'completion_tokens' => 22, 'total_tokens' => 33],
            $response['usage']
        );
    }

    public function testOpenAiCompatibleProviderWithoutUsageInResponseGivesZeros(): void
    {
        $provider = new OpenAI('key', 'gpt-4o');
        $this->injectClient($provider, new RequestCapturingHttpClient([
            'choices' => [['message' => ['content' => 'ok']]],
        ]));

        $response = $provider->send([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            $response['usage']
        );
    }

    public function testAnthropicProviderSurfacesUsageFromApiResponse(): void
    {
        $provider = new Anthropic('key', 'claude-3-5-sonnet-20240620');
        $this->injectClient($provider, new RequestCapturingHttpClient([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 300, 'output_tokens' => 100],
        ]));

        $response = $provider->send([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame(
            ['prompt_tokens' => 300, 'completion_tokens' => 100, 'total_tokens' => 400],
            $response['usage']
        );
    }

    public function testOpenAiStreamCapturesUsageFromFinalChunkWhenPresent(): void
    {
        $provider = new OpenAI('key', 'gpt-4o');
        $chunks = [
            "data: " . json_encode(['choices' => [['delta' => ['content' => 'Hel']]]]) . "\n\n",
            "data: " . json_encode(['choices' => [['delta' => ['content' => 'lo!']]]]) . "\n\n",
            "data: " . json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7]]) . "\n\n",
            "data: [DONE]\n\n",
        ];
        $this->injectClient($provider, new \Tests\SseEmittingHttpClient($chunks));

        $result = $provider->stream([['role' => 'user', 'content' => 'Hi']], function () {});

        $this->assertSame('Hello!', $result['content']);
        $this->assertSame(
            ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7],
            $result['usage']
        );
    }

    public function testOpenAiStreamWithoutUsageGivesZeros(): void
    {
        $provider = new OpenAI('key', 'gpt-4o');
        $chunks = [
            "data: " . json_encode(['choices' => [['delta' => ['content' => 'Hi']]]]) . "\n\n",
            "data: [DONE]\n\n",
        ];
        $this->injectClient($provider, new \Tests\SseEmittingHttpClient($chunks));

        $result = $provider->stream([['role' => 'user', 'content' => 'Hi']], function () {});

        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            $result['usage']
        );
    }

    public function testAgentPricingUsesRealProviderModelName(): void
    {
        $provider = new OpenAI('key', 'gpt-4o');
        $this->injectClient($provider, new RequestCapturingHttpClient([
            'choices' => [['message' => ['content' => 'ok']]],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 1000, 'total_tokens' => 2000],
        ]));

        $agent = new Agent($provider);
        $agent->chat('Hi');

        $this->assertSame(2000, $agent->usage()->totalTokens);
        $this->assertEqualsWithDelta(0.0125, $agent->usage()->estimatedCost, 1e-9);
    }
}
