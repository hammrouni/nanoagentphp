<?php

declare(strict_types=1);

namespace Tests\Governance;

use NanoAgent\Governance\AuditLog;
use PHPUnit\Framework\TestCase;

class AuditLogTest extends TestCase
{
    public function testAuditChainVerification(): void
    {
        $log = new AuditLog();
        $log->append('t1', 's1', 'r1', 'start', ['msg' => 'run started']);
        $log->append('t1', 's1', 'r1', 'end', ['msg' => 'run ended']);

        $this->assertTrue($log->verify());
    }

    public function testTamperDetection(): void
    {
        $log = new AuditLog();
        $log->append('t1', 's1', 'r1', 'start', ['msg' => 'run started']);

        // Accessing private property via reflection to tamper
        $reflection = new \ReflectionClass($log);
        $entriesProperty = $reflection->getProperty('entries');
        $entriesProperty->setAccessible(true);
        $entries = $entriesProperty->getValue($log);
        $entries[0]['payload']['msg'] = 'tampered';
        $entriesProperty->setValue($log, $entries);

        $this->assertFalse($log->verify());
    }

    public function testExportReturnsHashChainedEntriesThatVerifyEndToEnd(): void
    {
        $log = new AuditLog();
        $log->append('tenant-a', 'session-a', 'run-a', 'policy.decision', ['rule_id' => 'R1', 'effect' => 'deny']);
        $log->append('tenant-a', 'session-a', 'run-a', 'policy.denied', ['rule_id' => 'R1', 'tool' => 'write']);
        $log->append('tenant-a', 'session-a', 'run-a', 'run.end', ['status' => 'ok']);

        $exported = $log->export();

        $this->assertCount(3, $exported);
        $this->assertSame('0', $exported[0]['prevHash']);
        $this->assertSame($exported[0]['hash'], $exported[1]['prevHash']);
        $this->assertSame($exported[1]['hash'], $exported[2]['prevHash']);

        foreach ($exported as $index => $entry) {
            $this->assertSame((string) $index, $entry['id']);
            $this->assertSame('tenant-a', $entry['tenantId']);
            $this->assertSame('session-a', $entry['sessionId']);
            $this->assertSame('run-a', $entry['runId']);
            $this->assertIsInt($entry['timestamp']);
            $this->assertIsString($entry['event']);
            $this->assertIsArray($entry['payload']);
            $this->assertIsString($entry['hash']);
            $this->assertIsString($entry['prevHash']);
        }

        $this->assertTrue($log->verify());
        $this->assertTrue(AuditLog::verifyEntries($exported));
    }

    public function testExportIsSnapshotAndDoesNotBreakHashChain(): void
    {
        $log = new AuditLog();
        $log->append('t1', 's1', 'r1', 'first', ['n' => 1]);

        $exported = $log->export();
        $this->assertCount(1, $exported);
        $this->assertTrue(AuditLog::verifyEntries($exported));

        // Mutating exported snapshot must not affect the log's chain.
        $exported[0]['payload']['n'] = 999;
        $this->assertFalse(AuditLog::verifyEntries($exported));
        $this->assertTrue($log->verify());

        $log->append('t1', 's1', 'r1', 'second', ['n' => 2]);
        $this->assertTrue($log->verify());

        $exportedAfter = $log->export();
        $this->assertCount(2, $exportedAfter);
        $this->assertSame($exportedAfter[0]['hash'], $exportedAfter[1]['prevHash']);
        $this->assertTrue(AuditLog::verifyEntries($exportedAfter));
    }

    public function testVerifyEntriesDetectsTamperedExport(): void
    {
        $log = new AuditLog();
        $log->append('t1', 's1', 'r1', 'event', ['a' => 1]);
        $log->append('t1', 's1', 'r1', 'event2', ['b' => 2]);

        $exported = $log->export();
        $exported[1]['payload']['b'] = 3;

        $this->assertFalse(AuditLog::verifyEntries($exported));
    }
}
