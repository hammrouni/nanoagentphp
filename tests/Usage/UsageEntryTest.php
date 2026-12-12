<?php

declare(strict_types=1);

namespace Tests\Usage;

use NanoAgent\Usage\UsageEntry;
use PHPUnit\Framework\TestCase;

class UsageEntryTest extends TestCase
{
    public function testHoldsTypedValues(): void
    {
        $entry = new UsageEntry(
            promptTokens: 120,
            completionTokens: 30,
            totalTokens: 150,
            estimatedCost: 0.00105,
            model: 'gpt-4o',
            provider: 'OpenAI',
            timestamp: 1700000000.5
        );

        $this->assertSame(120, $entry->promptTokens);
        $this->assertSame(30, $entry->completionTokens);
        $this->assertSame(150, $entry->totalTokens);
        $this->assertSame(0.00105, $entry->estimatedCost);
        $this->assertSame('gpt-4o', $entry->model);
        $this->assertSame('OpenAI', $entry->provider);
        $this->assertSame(1700000000.5, $entry->timestamp);
    }

    public function testPropertiesAreReadonly(): void
    {
        $entry = new UsageEntry(0, 0, 0, 0.0, '', '', 0.0);

        $this->expectException(\Error::class);
        $entry->promptTokens = 99;
    }

    public function testZeroEntryRepresentsMissingUsage(): void
    {
        $entry = new UsageEntry(0, 0, 0, 0.0, 'm', 'P', 0.0);

        $this->assertSame(0, $entry->promptTokens);
        $this->assertSame(0, $entry->completionTokens);
        $this->assertSame(0, $entry->totalTokens);
        $this->assertSame(0.0, $entry->estimatedCost);
    }
}
