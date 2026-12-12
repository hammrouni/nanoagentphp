<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * Append-only hash-chained audit log.
 *
 * Each entry includes prevHash/hash so the chain can be verified end-to-end.
 * Export returns a stable, verifiable snapshot suitable for external
 * verification or replay.
 */
class AuditLog
{
    private string $lastHash = '0';

    /** @var array<int, array<string, mixed>> */
    private array $entries = [];

    /**
     * @param array<string, mixed> $payload
     */
    public function append(
        string $tenantId,
        string $sessionId,
        string $runId,
        string $event,
        array $payload
    ): void {
        $entry = [
            'id' => (string) count($this->entries),
            'tenantId' => $tenantId,
            'sessionId' => $sessionId,
            'runId' => $runId,
            'timestamp' => time(),
            'event' => $event,
            'payload' => $payload,
            'prevHash' => $this->lastHash,
        ];

        $hash = $this->calculateHash($entry);
        $entry['hash'] = $hash;
        $this->lastHash = $hash;
        $this->entries[] = $entry;
    }

    /**
     * Export the hash-chained audit entries in a stable, verifiable format.
     *
     * The returned entries include id, tenantId, sessionId, runId, timestamp,
     * event, payload, prevHash, and hash. The export is a snapshot copy and can
     * be verified with {@see self::verifyEntries()}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function export(): array
    {
        return array_map(static fn(array $entry): array => $entry, $this->entries);
    }

    public function verify(): bool
    {
        return self::verifyEntries($this->entries);
    }

    /**
     * Verify a hash-chained audit entry list (as returned by export()).
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function verifyEntries(array $entries): bool
    {
        $expectedPrevHash = '0';
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return false;
            }

            $hash = $entry['hash'] ?? null;
            $prevHash = $entry['prevHash'] ?? null;
            if (!is_string($hash) || !is_string($prevHash)) {
                return false;
            }

            $withoutHash = $entry;
            unset($withoutHash['hash']);

            if ($hash !== self::calculateHashForEntry($withoutHash)) {
                return false;
            }

            if ($prevHash !== $expectedPrevHash) {
                return false;
            }

            $expectedPrevHash = $hash;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function calculateHash(array $entry): string
    {
        return self::calculateHashForEntry($entry);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function calculateHashForEntry(array $entry): string
    {
        ksort($entry);

        return hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR));
    }
}
