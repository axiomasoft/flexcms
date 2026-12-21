<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Media\Data\MediaConversionRef;

final readonly class ImageUse
{
    public function __construct(
        public SourceRef $source,
        public MediaConversionRef $conversion,
        public string $consumer,
        public int $revision,
        public string $useId,
        public string $instance,
        public string $slot,
    ) {}
}
