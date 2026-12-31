<?php

declare(strict_types=1);

namespace Flex\Dam\Conversions\Contracts;

use Flex\Dam\Conversions\Data\ConversionStatus;
use Flex\Dam\Data\MediaContext;
use Flex\Dam\Data\MediaConversionRef;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface ConversionOperations
{
    public function inspect(MediaContext $context, MediaConversionRef $ref): ConversionStatus;
}
