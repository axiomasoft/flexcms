<?php

declare(strict_types=1);

namespace Flex\Intl\Locale\Contracts;

use Flex\Intl\Locale\Data\LocaleInputs;
use Flex\Intl\Locale\Data\LocalePolicy;
use Flex\Intl\Locale\Data\LocaleResolution;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface LocaleResolver
{
    public function resolve(LocaleInputs $inputs, LocalePolicy $policy): LocaleResolution;
}
