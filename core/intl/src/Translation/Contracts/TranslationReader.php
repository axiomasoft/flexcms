<?php

declare(strict_types=1);

namespace Flex\Intl\Translation\Contracts;

use Flex\Intl\Locale\Data\LocaleResolution;
use Flex\Intl\Translation\Data\LocalizedText;
use Flex\Intl\Translation\Data\TranslationResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TranslationReader
{
    public function read(LocalizedText $text, LocaleResolution $locale): TranslationResult;
}
