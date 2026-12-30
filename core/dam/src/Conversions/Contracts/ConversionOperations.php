<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Conversions\Contracts;

use FlexCMS\Dam\Conversions\Data\ConversionStatus;
use FlexCMS\Dam\Data\MediaContext;
use FlexCMS\Dam\Data\MediaConversionRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface ConversionOperations
{
    public function inspect(MediaContext $context, MediaConversionRef $ref): ConversionStatus;
}
