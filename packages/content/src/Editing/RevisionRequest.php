<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

/**
 * Request DTO for clean-slate v2 SealRevision::sealDocument().
 */
final readonly class RevisionRequest
{
    public function __construct(
        public string $documentId,
        public string $locale,
        public int $expectedDraftVersion,
        public string $source = 'draft',
        public int $format = 1,
        public int $schemaVersion = 1,
    ) {}
}
