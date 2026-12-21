<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class SealRequest
{
    public function __construct(
        public string $nodeId,
        public string $locale,
        public ?int $expectedDraftVersion = null,
        public ?int $restoreFromRevision = null,
        public string $source = 'draft',
    ) {
        if ($nodeId === '' || strlen($nodeId) > 96) {
            throw new ContentException('invalid_node_id', 422, 'SealRequest requires valid nodeId.');
        }
        if ($locale === '' || strlen($locale) > 16) {
            throw new ContentException('invalid_locale', 422, 'SealRequest requires valid locale.');
        }
        if ($expectedDraftVersion === null && $restoreFromRevision === null) {
            throw new ContentException('invalid_seal_request', 422, 'SealRequest requires expectedDraftVersion or restoreFromRevision.');
        }
        if ($source === '' || strlen($source) > 96) {
            throw new ContentException('invalid_source', 422, 'SealRequest source must be 1..96 characters.');
        }
    }
}
