<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

/**
 * Immutable summary row for release history listings returned by PublicationManager::history().
 */
final readonly class ReleaseSummary
{
    public function __construct(
        public int $releaseNo,
        public ?int $baseReleaseNo,
        public string $operationKey,
        public string $subjectId,
        public string $impactHash,
        public string $manifestHash,
        public string $eventId,
        public string $createdAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            releaseNo: isset($row['release_no']) && is_numeric($row['release_no']) ? (int) $row['release_no'] : 0,
            baseReleaseNo: isset($row['base_release_no']) && is_numeric($row['base_release_no']) ? (int) $row['base_release_no'] : null,
            operationKey: isset($row['operation_key']) && is_string($row['operation_key']) ? $row['operation_key'] : '',
            subjectId: isset($row['subject_id']) && is_string($row['subject_id']) ? $row['subject_id'] : '',
            impactHash: isset($row['impact_hash']) && is_string($row['impact_hash']) ? $row['impact_hash'] : '',
            manifestHash: isset($row['manifest_hash']) && is_string($row['manifest_hash']) ? $row['manifest_hash'] : '',
            eventId: isset($row['event_id']) && is_string($row['event_id']) ? $row['event_id'] : '',
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : '',
        );
    }
}
