<?php

declare(strict_types=1);

namespace Tests\Usage;

use NanoAgent\Usage\RateTable;
use PHPUnit\Framework\TestCase;

class RateTableTest extends TestCase
{
    public function testDefaultRatesContainCommonModels(): void
    {
        $table = new RateTable();

        $this->assertNotNull($table->rateFor('gpt-4o'));
        $this->assertNotNull($table->rateFor('gpt-4o-mini'));
        $this->assertNotNull($table->rateFor('claude-3-5-sonnet-20240620'));
        $this->assertNotNull($table->rateFor('llama-3.3-70b-versatile'));
        $this->assertNotNull($table->rateFor('deepseek-chat'));
    }

    public function testRateForUnknownModelIsNull(): void
    {
        $table = new RateTable();

        $this->assertNull($table->rateFor('nonexistent-model'));
    }

    public function testEstimateCostFormula(): void
    {
        // $2 per 1K input, $4 per 1K output.
        $table = new RateTable(['m' => ['input' => 2.0, 'output' => 4.0]]);

        // 1500 input * 2.0/1000 = 3.0 ; 250 output * 4.0/1000 = 1.0 ; total 4.0
        $this->assertEqualsWithDelta(4.0, $table->estimateCost('m', 1500, 250), 1e-9);
    }

    public function testEstimateCostForUnknownModelIsZero(): void
    {
        $table = new RateTable();

        $this->assertSame(0.0, $table->estimateCost('unknown', 1000, 1000));
    }

    public function testEstimateCostWithZeroTokensIsZero(): void
    {
        $table = new RateTable(['m' => ['input' => 2.0, 'output' => 4.0]]);

        $this->assertSame(0.0, $table->estimateCost('m', 0, 0));
    }

    public function testSetRateAddsAndOverridesAtRuntime(): void
    {
        $table = new RateTable();

        $table->setRate('custom-model', 0.1, 0.2);
        $this->assertSame(['input' => 0.1, 'output' => 0.2], $table->rateFor('custom-model'));

        $table->setRate('custom-model', 0.3, 0.4);
        $this->assertSame(['input' => 0.3, 'output' => 0.4], $table->rateFor('custom-model'));
    }

    public function testRemoveRate(): void
    {
        $table = new RateTable();
        $this->assertNotNull($table->rateFor('gpt-4o'));

        $table->removeRate('gpt-4o');

        $this->assertNull($table->rateFor('gpt-4o'));
        $this->assertSame(0.0, $table->estimateCost('gpt-4o', 10, 10));
    }

    public function testEmptyTableDisablesCostEstimation(): void
    {
        $table = new RateTable([]);

        $this->assertSame([], $table->all());
        $this->assertNull($table->rateFor('gpt-4o'));
        $this->assertSame(0.0, $table->estimateCost('gpt-4o', 10_000, 10_000));
    }

    public function testAllReturnsCopyNotInternalState(): void
    {
        $table = new RateTable(['m' => ['input' => 1.0, 'output' => 1.0]]);

        $copy = $table->all();
        $copy['injected'] = ['input' => 9.0, 'output' => 9.0];

        $this->assertNull($table->rateFor('injected'));
    }

    public function testDefaultRatesMatchKnownPublishedPrices(): void
    {
        // Spot-check two entries so an accidental edit to the table is caught.
        $rates = RateTable::defaultRates();

        $this->assertSame(['input' => 0.0025, 'output' => 0.01], $rates['gpt-4o']);
        $this->assertSame(['input' => 0.00027, 'output' => 0.0011], $rates['deepseek-chat']);
    }
}
