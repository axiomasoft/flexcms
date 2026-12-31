<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Dam\Data\ConversionInput;
use Flex\Dam\Data\ConversionOutput;
use Flex\Dam\Data\ConversionProfile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ConversionDriver
{
    public function profile(): ConversionProfile;

    public function convert(ConversionInput $input): ConversionOutput;
}
