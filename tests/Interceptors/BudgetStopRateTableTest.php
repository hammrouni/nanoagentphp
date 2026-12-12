<?php

declare(strict_types=1);

namespace Tests\Interceptors;

use NanoAgent\Agent;
use NanoAgent\Exceptions\AgentException;
use NanoAgent\Interceptors\BudgetStopInterceptor;
use NanoAgent\Providers\MockProvider;
use NanoAgent\Usage\RateTable;
use PHPUnit\Framework\TestCase;

/**
 * BudgetStopInterceptor priced with a RateTable, and cost-only budgets.
 */
class BudgetStopRateTableTest extends TestCase
{
    private const USAGE = ['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500];

    private function gpt4o(array $responses): MockProvider
    {
        return new class($responses) extends MockProvider {
            public string $model = 'gpt-4o';
        };
    }

    public function testRateTableCostMatchesAgentUsage(): void
    {
        $agent = new Agent($this->gpt4o([['content' => 'a', 'usage' => self::USAGE]]));
        $budget = new BudgetStopInterceptor(maxCostUsd: 1.0, rateTable: $agent->rateTable(), model: 'gpt-4o');
        $agent->middleware($budget);
        $agent->chat('hi');

        // 1000 in * 0.0025/1K + 500 out * 0.01/1K = 0.0075
        $this->assertEqualsWithDelta(0.0075, $budget->getTotalCostUsd(), 1e-12);
        $this->assertEqualsWithDelta($agent->usage()->estimatedCost, $budget->getTotalCostUsd(), 1e-12);
    }

    public function testCostOnlyBudgetStopsTheRun(): void
    {
        $agent = new Agent($this->gpt4o([
            ['content' => 'a', 'usage' => self::USAGE],
            ['content' => 'b', 'usage' => self::USAGE],
            ['content' => 'c', 'usage' => self::USAGE],
        ]));
        $budget = new BudgetStopInterceptor(maxCostUsd: 0.01, rateTable: $agent->rateTable(), model: 'gpt-4o');
        $agent->middleware($budget);

        $this->assertSame('a', $agent->chat('one'));   // $0.0075
        $this->assertSame('b', $agent->chat('two'));   // $0.015: crosses the cap, answer still delivered
        $this->assertTrue($budget->isExceeded());

        try {
            $agent->chat('three');
            $this->fail('Expected AgentException');
        } catch (AgentException $e) {
            $this->assertSame('Cost budget exceeded: $0.015 / $0.01 used', $e->getMessage());
        }
    }

    public function testResponseThatCrossesTheCapIsCountedInUsage(): void
    {
        $agent = new Agent($this->gpt4o([['content' => 'a', 'usage' => self::USAGE]]));
        $budget = new BudgetStopInterceptor(maxCostUsd: 0.001, rateTable: $agent->rateTable(), model: 'gpt-4o');
        $agent->middleware($budget);

        $agent->chat('one');

        $this->assertEqualsWithDelta($budget->getTotalCostUsd(), $agent->usage()->estimatedCost, 1e-12);
        $this->assertSame(1500, $agent->usage()->totalTokens);
    }

    public function testToolsDoNotRunOnceTheCapIsReached(): void
    {
        $ran = 0;
        $tool = new \NanoAgent\Tools\FunctionTool('noop', 'No-op', ['type' => 'object', 'properties' => []], function () use (&$ran) {
            $ran++;
            return 'ok';
        });
        $agent = new Agent(new MockProvider([[
            'content' => '',
            'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'noop', 'arguments' => '{}']]],
            'usage' => self::USAGE,
        ]]), '', [$tool]);
        $agent->middleware(new BudgetStopInterceptor(maxTokens: 1000));

        try {
            $agent->chat('go');
            $this->fail('Expected AgentException');
        } catch (AgentException $e) {
            $this->assertStringContainsString('Token budget exceeded', $e->getMessage());
        }
        $this->assertSame(0, $ran);
        $this->assertSame(1500, $agent->usage()->totalTokens);
    }

    public function testResponseModelOverridesConfiguredModel(): void
    {
        $budget = new BudgetStopInterceptor(maxCostUsd: 1.0, rateTable: new RateTable(), model: 'gpt-4o');
        $agent = new Agent(new MockProvider([['content' => 'a', 'usage' => self::USAGE, 'model' => 'gpt-4o-mini']]));
        $agent->middleware($budget);
        $agent->chat('hi');

        $expected = (new RateTable())->estimateCost('gpt-4o-mini', 1000, 500);
        $this->assertEqualsWithDelta($expected, $budget->getTotalCostUsd(), 1e-12);
    }

    public function testUnknownModelFallsBackToFlatRate(): void
    {
        $budget = new BudgetStopInterceptor(maxCostUsd: 1.0, costPer1kTokens: 0.002, rateTable: new RateTable(), model: 'my-finetune');
        $agent = new Agent(new MockProvider([['content' => 'a', 'usage' => self::USAGE]]));
        $agent->middleware($budget);
        $agent->chat('hi');

        $this->assertEqualsWithDelta(1.5 * 0.002, $budget->getTotalCostUsd(), 1e-12);
    }

    public function testNeedsAtLeastOneLimit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BudgetStopInterceptor();
    }

    public function testCostCapNeedsAPrice(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxCostUsd needs a price');
        new BudgetStopInterceptor(maxCostUsd: 0.5);
    }

    public function testTokenOnlyBudgetHasNoCostCap(): void
    {
        $budget = new BudgetStopInterceptor(maxTokens: 100);
        $this->assertSame(100, $budget->getMaxTokens());
        $this->assertNull($budget->getMaxCostUsd());
    }
}
