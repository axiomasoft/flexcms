<?php

declare(strict_types=1);

namespace Vaulter\Media\Enums\Conversions;

use Packman\Attributes\Api;

/**
 * Resizing strategy applied when generating a derived image conversion.
 */
#[Api(since: '1.0')]
enum ConversionFit: string
{
    /** Fit completely inside the target box preserving aspect ratio (no upscaling). */
    case Contain = 'contain';

    /** Fill the target box preserving aspect ratio and crop overflow around the focal point. */
    case Cover = 'cover';

    /** Crop strictly to the target dimensions anchored on the focal point. */
    case Crop = 'crop';

    /** Scale to exact target dimensions. */
    case Scale = 'scale';
}
