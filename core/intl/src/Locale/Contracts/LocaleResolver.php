<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Locale\Contracts;

use FlexCMS\Intl\Locale\Data\LocaleInputs;
use FlexCMS\Intl\Locale\Data\LocalePolicy;
use FlexCMS\Intl\Locale\Data\LocaleResolution;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface LocaleResolver
{
    public function resolve(LocaleInputs $inputs, LocalePolicy $policy): LocaleResolution;
}
