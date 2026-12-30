<?php

declare(strict_types=1);

namespace Vaulter\Media\Contracts\Conversions;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Media\Conversions\ConversionSpec;
use Vaulter\Media\Conversions\ConvertedOutput;
use Vaulter\Media\ValueObjects\Attachments\FocalPoint;

/**
 * Extension seam for rasterizing/transforming media streams into derived variants (GD, Imagick, libvips, etc.).
 */
#[Spi(SpiKind::Implement, since: '1.0')]
interface ConversionDriver
{
    public function supports(string $sourceMimeType, ConversionSpec $spec): bool;

    /**
     * Transform the readable source stream according to $spec and optional $focalPoint.
     * Caller closes the input stream and owns closing the returned {@see ConvertedOutput}.
     *
     * @param resource $sourceStream
     */
    public function convert(
        mixed $sourceStream,
        string $sourceMimeType,
        ConversionSpec $spec,
        ?FocalPoint $focalPoint = null,
    ): ConvertedOutput;
}
