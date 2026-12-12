<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Harness\Trace\Trace;
use PHPUnit\Framework\TestCase;

class TraceTest extends TestCase
{
    public function testTraceRecordsEventsWithMetadata(): void
    {
        $trace = new Trace('tenant-1', 'session-1', 'run-1');
        $trace->record('middleware', ['name' => 'logging']);

        $events = $trace->getEvents();
        $this->assertCount(1, $events);
        $this->assertSame('tenant-1', $events[0]['tenantId']);
        $this->assertSame('session-1', $events[0]['sessionId']);
        $this->assertSame('run-1', $events[0]['runId']);
        $this->assertSame('middleware', $events[0]['type']);
    }

    public function testTraceRecordsStructuredMetadataWithTraceIdAndPrincipal(): void
    {
        $trace = new Trace(
            'tenant-1',
            'session-2',
            'run-3',
            'trace-4',
            'user-9',
            ['admin', 'editor'],
            ['group-a']
        );

        $trace->record('policy.decision', ['rule_id' => 'R1', 'effect' => 'deny']);

        $events = $trace->getEvents();
        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertSame('trace-4', $event['traceId']);
        $this->assertSame('trace-4', $event['trace_id']);
        $this->assertSame('tenant-1', $event['tenantId']);
        $this->assertSame('tenant-1', $event['tenant_id']);
        $this->assertSame('session-2', $event['sessionId']);
        $this->assertSame('session-2', $event['session_id']);
        $this->assertSame('run-3', $event['runId']);
        $this->assertSame('run-3', $event['run_id']);
        $this->assertSame('policy.decision', $event['type']);
        $this->assertSame(['rule_id' => 'R1', 'effect' => 'deny'], $event['data']);
        $this->assertIsFloat($event['timestamp']);

        $this->assertSame(
            [
                'id' => 'user-9',
                'roles' => ['admin', 'editor'],
                'groups' => ['group-a'],
            ],
            $event['principal']
        );
    }

    public function testTraceDefaultsTraceIdToRunIdAndNormalizesPrincipal(): void
    {
        $trace = new Trace('t', 's', 'run-42', null, 'u1', ['admin', '', 1, 'user'], ['g1', null, '']);

        $this->assertSame('run-42', $trace->getTraceId());
        $this->assertSame('t', $trace->getTenantId());
        $this->assertSame('s', $trace->getSessionId());
        $this->assertSame('run-42', $trace->getRunId());
        $this->assertSame([
            'id' => 'u1',
            'roles' => ['admin', 'user'],
            'groups' => ['g1'],
        ], $trace->getPrincipal());

        $trace->record('run.start');
        $event = $trace->getEvents()[0];
        $this->assertSame('run-42', $event['traceId']);
        $this->assertSame([], $event['data']);
        $this->assertSame($trace->getPrincipal(), $event['principal']);
    }
}
