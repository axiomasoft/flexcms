<?php

declare(strict_types=1);

namespace Vaulter\Media\Contracts\Attachments;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Media\Attachments\MediaCollectionRegistry;
use Vaulter\Media\Conversions\MediaConversionRegistry;

/**
 * Optional contract implemented by host Eloquent models to declaratively register named media
 * collections (slots, MIME/size/limit rules, fallbacks) and image conversion presets.
 */
#[Spi(SpiKind::Implement, since: '1.0')]
interface HasMedia
{
    public function registerMediaCollections(MediaCollectionRegistry $collections): void;

    public function registerMediaConversions(MediaConversionRegistry $conversions): void;
}
