<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

/**
 * Parameters for upserting one localized document variant.
 */
final readonly class DocumentVariantUpdate
{
    /**
     * @param  ?array<string, mixed>  $seoMeta
     * @param  ?array<string, mixed>  $customAttrs
     */
    public function __construct(
        public string $locale,
        public string $slug,
        public string $title,
        public ?array $seoMeta = null,
        public ?array $customAttrs = null,
        public string $status = 'draft',
    ) {}
}
