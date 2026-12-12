<?php

declare(strict_types=1);

namespace Tests\Usage;

use NanoAgent\Usage\SessionUsage;
use NanoAgent\Usage\UsageEntry;
use PHPUnit\Framework\TestCase;

class SessionUsageTest extends TestCase
{
    private function entry(int $in, int $out, float $cost): UsageEntry
    {
        return new UsageEntry($in, $out, $in + $out, $cost, 'm', 'P', 0.0);
    }

    public function testStartsAtZero(): void
    {
        $usage = new SessionUsage();

        $this->assertSame(0, $usage->inputTokens);
        $this->assertSame(0, $usage->outputTokens);
        $this->assertSame(0, $usage->totalTokens);
        $this->assertSame(0.0, $usage->estimatedCost);
    }

    public function testAddAccumulatesAcrossTurns(): void
    {
        $usage = new SessionUsage();

        $usage->add($this->entry(100, 50, 0.001));
        $usage->add($this->entry(200, 80, 0.002));
        $usage->add($this->entry(10, 5, 0.0005));

        $this->assertSame(310, $usage->inputTokens);
        $this->assertSame(135, $usage->outputTokens);
        $this->assertSame(445, $usage->totalTokens);
        $this->assertEqualsWithDelta(0.0035, $usage->estimatedCost, 1e-9);
    }

    public function testAddReturnsSelfForChaining(): void
    {
        $usage = new SessionUsage();

        $result = $usage
            ->add($this->entry(1, 1, 0.0))
            ->add($this->entry(2, 2, 0.0));

        $this->assertSame($usage, $result);
        $this->assertSame(3, $usage->inputTokens);
        $this->assertSame(6, $usage->totalTokens);
    }

    public function testRollUpMathMatchesSumOfEntries(): void
    {
        $entries = [
            $this->entry(120, 30, 0.00105),
            $this->entry(450, 150, 0.0045),
            $this->entry(7, 3, 0.00005),
        ];

        $usage = new SessionUsage();
        foreach ($entries as $e) {
            $usage->add($e);
        }

        $this->assertSame(
            array_sum(array_map(fn($e) => $e->promptTokens, $entries)),
            $usage->inputTokens
        );
        $this->assertSame(
            array_sum(array_map(fn($e) => $e->completionTokens, $entries)),
            $usage->outputTokens
        );
        $this->assertSame(
            array_sum(array_map(fn($e) => $e->totalTokens, $entries)),
            $usage->totalTokens
        );
        $this->assertEqualsWithDelta(
            array_sum(array_map(fn($e) => $e->estimatedCost, $entries)),
            $usage->estimatedCost,
            1e-9
        );
    }

    public function testAddingZeroEntryLeavesTotalsUnchanged(): void
    {
        $usage = new SessionUsage();
        $usage->add($this->entry(100, 50, 0.001));

        $usage->add($this->entry(0, 0, 0.0));

        $this->assertSame(100, $usage->inputTokens);
        $this->assertSame(50, $usage->outputTokens);
        $this->assertSame(150, $usage->totalTokens);
        $this->assertSame(0.001, $usage->estimatedCost);
    }

    public function testToArrayShape(): void
    {
        $usage = new SessionUsage();
        $usage->add($this->entry(100, 50, 0.0015));

        $this->assertSame([
            'inputTokens' => 100,
            'outputTokens' => 50,
            'totalTokens' => 150,
            'estimatedCost' => 0.0015,
        ], $usage->toArray());
    }

    public function testToStringIsHumanReadable(): void
    {
        $usage = new SessionUsage();
        $usage->add($this->entry(1000, 500, 0.0125));

        $this->assertSame(
            'Tokens: 1000 input, 500 output, 1500 total | Cost: $0.0125',
            (string) $usage
        );
    }
}
