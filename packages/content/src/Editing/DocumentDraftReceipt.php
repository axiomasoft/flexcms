<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

/**
 * Immutable receipt returned by SaveDraft::saveDocument() after CAS commit or exact replay.
 */
final readonly class DocumentDraftReceipt
{
    /**
     * @param  array<string, mixed>  $document
     */
    public function __construct(
        public string $documentId,
        public string $locale,
        public int $version,
        public ?int $baseRevision,
        public string $operationKey,
        public string $inputHash,
        public string $documentHash,
        public bool $replayed,
        public array $document,
    ) {}
}
