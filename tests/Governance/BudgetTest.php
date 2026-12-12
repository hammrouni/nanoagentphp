<?php
declare(strict_types=1);

namespace Tests\Governance;

use NanoAgent\Governance\Budget;
use PHPUnit\Framework\TestCase;

class BudgetTest extends TestCase
{
    public function testBudgetCreation(): void
    {
        $budget = new Budget(1000, 50, 60);
        $this->assertEquals(1000, $budget->maxTokens);
        $this->assertEquals(50, $budget->maxCost);
        $this->assertEquals(60, $budget->maxTimeSeconds);
    }
}
