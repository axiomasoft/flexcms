<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal\Services;

use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAppendResult;
use Chatom\Audit\Exceptions\AuditContentConflict;
use Chatom\Audit\Internal\AuditContent;
use Packman\Attributes\Internal;

/**
 * In-process adapter for tests that need to inspect A24 rows without I/O.
 */
#[Internal]
final class RecordingAuditRecorder implements IdempotentAuditSink
{
    /**
     * @var list<AuditRecord>
     */
    private array $records = [];

    public function append(AuditRecord $record, string $contentHash): AuditAppendResult
    {
        if ($record->id === null || ! hash_equals(AuditContent::hash($record), $contentHash)) {
            throw new AuditContentConflict;
        }
        foreach ($this->records as $existing) {
            if ($existing->id === $record->id) {
                if (! hash_equals(AuditContent::hash($existing), $contentHash)) {
                    throw new AuditContentConflict;
                }

                return AuditAppendResult::AlreadyPresent;
            }
        }
        $this->records[] = $record;

        return AuditAppendResult::Appended;
    }

    /** @return list<AuditRecord> */
    public function recorded(): array
    {
        return $this->records;
    }
}
