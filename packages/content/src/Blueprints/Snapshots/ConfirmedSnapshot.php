<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

use FlexCMS\Content\Blueprints\Exceptions\SchemaCompileException;

/**
 * Published, confirmed immutable snapshot of a generic Blueprint collection.
 */
final readonly class ConfirmedSnapshot
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public string $revision,
        public string $releaseRef,
        public string $confirmedBy,
        public string $installationId,
        public string $siteId,
        public string $locale,
        public int $schemaVersion,
        public CollectionKey $collectionKey,
        public array $context,
        public array $items,
        public string $sourceDigest,
    ) {
        if (trim($this->revision) === '' || strtolower(trim($this->revision)) === 'draft') {
            throw new SchemaCompileException(
                'unconfirmed_snapshot',
                "ConfirmedSnapshot requires a published non-draft revision, got '{$this->revision}'.",
            );
        }
        if (trim($this->releaseRef) === '' || trim($this->confirmedBy) === '') {
            throw new SchemaCompileException(
                'unconfirmed_snapshot',
                'ConfirmedSnapshot requires non-empty releaseRef and confirmedBy metadata.',
            );
        }
    }

    public static function confirm(
        RecordSnapshot $draft,
        SnapshotCheck $check,
        string $revision,
        string $releaseRef,
        string $confirmedBy,
    ): self {
        if ($check->status !== SnapshotCheck::STATUS_UNCHANGED
            || $check->actualDigest === null
            || ! hash_equals($draft->sourceDigest, $check->actualDigest)) {
            throw new SchemaCompileException(
                'snapshot_not_confirmed',
                "Cannot promote snapshot: confirmation status is '{$check->status}'.",
                ['status' => $check->status, 'reason' => $check->reason],
            );
        }

        return new self(
            revision: $revision,
            releaseRef: $releaseRef,
            confirmedBy: $confirmedBy,
            installationId: $draft->installationId,
            siteId: $draft->siteId,
            locale: $draft->locale,
            schemaVersion: $draft->schemaVersion,
            collectionKey: $draft->collectionKey,
            context: $draft->context,
            items: $draft->items,
            sourceDigest: $draft->sourceDigest,
        );
    }

    public function verifyDigest(): bool
    {
        $recomputed = RecordSnapshot::computeDigest(
            $this->installationId,
            $this->siteId,
            $this->locale,
            $this->collectionKey,
            $this->context,
            $this->items,
        );

        return hash_equals($this->sourceDigest, $recomputed);
    }
}
