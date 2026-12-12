<?php

declare(strict_types=1);

namespace Tests\Governance;

use NanoAgent\Governance\ApprovalRequest;
use NanoAgent\Governance\ApprovalService;
use PHPUnit\Framework\TestCase;

class ApprovalServiceTest extends TestCase
{
    public function testApprovalCallback(): void
    {
        $service = new ApprovalService(fn(ApprovalRequest $req) => $req->action === 'allow');
        
        $this->assertTrue($service->approve(new ApprovalRequest('allow', [], 'run1')));
        $this->assertFalse($service->approve(new ApprovalRequest('deny', [], 'run1')));
    }
}
