<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

/** Only the supplied keys participate in replay. Merge with the locked document at write time. */
final readonly class PageSeoPatch
{
    /** @param array<string, string|bool|null> $fields */
    public function __construct(
        public string $nodeId,
        public string $documentId,
        public string $locale,
        public int $expectedVersion,
        public string $operationKey,
        public array $fields,
    ) {}

    public function inputHash(): string
    {
        $fields = $this->fields;
        ksort($fields, SORT_STRING);

        return hash('sha256', json_encode([
            'cms.page.save_seo', $this->documentId, $this->locale,
            $this->expectedVersion, $this->operationKey, $fields,
        ], JSON_THROW_ON_ERROR));
    }
}
