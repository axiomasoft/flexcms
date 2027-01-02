<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

/**
 * Parameters for creating a new CMS document and its initial variant.
 */
final readonly class NewDocument
{
    /**
     * @param  array<string, mixed>  $seoMeta
     * @param  array<string, mixed>  $customAttrs
     */
    public function __construct(
        public string $handle,
        public NodeKind $kind,
        public string $locale,
        public string $slug,
        public string $title,
        public ?string $blueprintKey = null,
        public ?string $parentId = null,
        public array $seoMeta = [],
        public array $customAttrs = [],
        public ?string $documentId = null,
        public int $sortOrder = 0,
        public string $status = 'draft',
    ) {}
}
