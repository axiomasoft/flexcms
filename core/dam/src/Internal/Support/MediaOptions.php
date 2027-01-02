<?php

declare(strict_types=1);

namespace Flex\Dam\Internal\Support;

use Flex\Dam\Data\ImageLimits;
use Packman\Attributes\Internal;

/** @internal Package composition type. */
#[Internal]
final readonly class MediaOptions
{
    /**
     * @param  list<string>  $purposes
     * @param  list<string>  $allowedMimeTypes
     */
    public function __construct(
        public int $maxUploadBytes,
        public ImageLimits $limits,
        public array $purposes,
        public array $allowedMimeTypes,
        public string $conversionDriverTag,
        public ?string $sweepCron = '*/5 * * * *',
    ) {}
}
