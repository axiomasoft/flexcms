<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\ConversionInput;
use FlexCMS\Dam\Data\ConversionOutput;
use FlexCMS\Dam\Data\ConversionProfile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ConversionDriver
{
    public function profile(): ConversionProfile;

    public function convert(ConversionInput $input): ConversionOutput;
}
