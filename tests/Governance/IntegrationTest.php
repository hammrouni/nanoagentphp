<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

use PHPUnit\Framework\TestCase;

class IntegrationTest extends TestCase
{
    public function testPolicyDeniesUnapprovedWrite(): void
    {
        $agent = new \NanoAgent\Agent(['provider' => 'mock', 'api_key' => 'test']);

        $policy = new class implements Policy {
            public function decide(string $action, array $context): PolicyDecision
            {
                $tool = $context['tool'] ?? $action;
                $toolCallId = $context['tool_call_id'] ?? '';
                return PolicyDecision::deny('R-deny', 'denied by rule', is_string($toolCallId) ? $toolCallId : '', is_string($tool) ? $tool : $action);
            }
        };

        $approvalService = new ApprovalService(fn() => false);
        $agent->setGovernance($policy, $approvalService);

        $tool = new class implements \NanoAgent\Contracts\Tool {
            public function getName(): string { return 'write_file'; }
            public function execute(array $args): mixed { return 'success'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'write_file', 'parameters' => []]]; }
        };
        $agent->registerTool($tool);

        $agent->setProvider(new class implements \NanoAgent\Contracts\Provider {
            public function send(array $messages, array $tools = []): array {
                foreach ($messages as $msg) {
                    if (($msg['role'] ?? '') === 'tool') {
                        return ['content' => 'Final answer'];
                    }
                }
                return ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'write_file', 'arguments' => '{}']]]];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array {
                return $this->send($messages, $tools);
            }
        });

        $agent->chat('Hello');

        $history = $agent->getHistory();
        $this->assertEquals('assistant', $history[1]['role']);
        $this->assertEquals('tool', $history[2]['role']);
        $this->assertStringContainsString('tool_denied', $history[2]['content']);
        $this->assertStringContainsString('denied by rule', $history[2]['content']);
    }

    public function testPolicyAllowsApprovedWrite(): void
    {
        $agent = new \NanoAgent\Agent(['provider' => 'mock', 'api_key' => 'test']);

        $policy = new class implements Policy {
            public function decide(string $action, array $context): PolicyDecision
            {
                $tool = $context['tool'] ?? $action;
                $toolCallId = $context['tool_call_id'] ?? '';
                return PolicyDecision::requireApproval('R-approval', 'approval required', is_string($toolCallId) ? $toolCallId : '', is_string($tool) ? $tool : $action);
            }
        };

        $approvalService = new ApprovalService(fn() => true);
        $agent->setGovernance($policy, $approvalService);

        $tool = new class implements \NanoAgent\Contracts\Tool {
            public function getName(): string { return 'write_file'; }
            public function execute(array $args): mixed { return 'SUCCESS'; }
            public function toArray(): array { return ['type' => 'function', 'function' => ['name' => 'write_file', 'parameters' => []]]; }
        };
        $agent->registerTool($tool);

        $agent->setProvider(new class implements \NanoAgent\Contracts\Provider {
            public function send(array $messages, array $tools = []): array {
                foreach ($messages as $msg) {
                    if (($msg['role'] ?? '') === 'tool') {
                        return ['content' => 'Final answer'];
                    }
                }
                return ['tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'write_file', 'arguments' => '{}']]]];
            }
            public function stream(array $messages, callable $onToken, array $tools = []): array {
                return $this->send($messages, $tools);
            }
        });

        $agent->chat('Hello');

        $history = $agent->getHistory();
        $this->assertEquals('assistant', $history[1]['role']);
        $this->assertEquals('tool', $history[2]['role']);
        $this->assertEquals('SUCCESS', $history[2]['content']);
    }
}
