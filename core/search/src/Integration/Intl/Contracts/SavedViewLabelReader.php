<?php

declare(strict_types=1);

namespace Flex\Search\Integration\Intl\Contracts;

use Flex\Intl\Locale\Data\LocaleResolution;
use Flex\Intl\Translation\Data\TranslationResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SavedViewLabelReader
{
    /**
     * @param  array<string, string>  $localizedName
     */
    public function read(array $localizedName, LocaleResolution $locale): TranslationResult;
}
