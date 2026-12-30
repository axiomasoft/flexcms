<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use Packman\Attributes\Api;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Exceptions\Attachments\MediaConversionException;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * No-op {@see ConversionDriver} for installations delegating image transforms to an external CDN
 * or imgproxy via a custom {@see MediaUrlResolver}.
 */
#[Api(since: '1.0')]
final readonly class NullConversionDriver implements ConversionDriver
{
    public function supports(string $sourceMimeType, ConversionSpec $spec): bool
    {
        return false;
    }

    public function convert(
        mixed $sourceStream,
        string $sourceMimeType,
        ConversionSpec $spec,
        ?FocalPoint $focalPoint = null,
    ): ConvertedOutput {
        throw MediaConversionException::failed($spec->name(), 'No raster conversion driver is enabled.');
    }
}
