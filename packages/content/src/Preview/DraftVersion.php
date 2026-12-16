<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class DraftVersion
{
    public function __construct(
        public string $nodeId,
        public string $locale,
        public int $version,
        public string $theme = 'agency',
        public ?string $siteAlias = null,
    ) {
        if ($nodeId === '' || strlen($nodeId) > 96) {
            throw new ContentException('invalid_node_id', 422, 'DraftVersion requires valid nodeId.');
        }
        if ($locale === '' || strlen($locale) > 16) {
            throw new ContentException('invalid_locale', 422, 'DraftVersion requires valid locale.');
        }
        if ($version < 1) {
            throw new ContentException('invalid_draft_version', 422, 'DraftVersion requires version >= 1.');
        }
    }
}
