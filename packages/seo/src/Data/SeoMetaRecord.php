<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Data;

final readonly class SeoMetaRecord
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public string $locale,
        public ?int $revision = null,
        public ?string $metaTitle = null,
        public ?string $metaDescription = null,
        public ?string $canonicalUrl = null,
        public ?string $ogImageId = null,
        public ?string $robots = null,
        public int $version = 1,
    ) {}

    /**
     * @return array{
     *     metaTitle: ?string,
     *     metaDescription: ?string,
     *     canonicalUrl: ?string,
     *     ogImageId: ?string,
     *     robots: ?string,
     * }
     */
    public function toFormData(): array
    {
        return [
            'metaTitle' => $this->metaTitle,
            'metaDescription' => $this->metaDescription,
            'canonicalUrl' => $this->canonicalUrl,
            'ogImageId' => $this->ogImageId,
            'robots' => $this->robots,
        ];
    }
}
