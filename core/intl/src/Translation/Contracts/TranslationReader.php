<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Translation\Contracts;

use FlexCMS\Intl\Locale\Data\LocaleResolution;
use FlexCMS\Intl\Translation\Data\LocalizedText;
use FlexCMS\Intl\Translation\Data\TranslationResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TranslationReader
{
    public function read(LocalizedText $text, LocaleResolution $locale): TranslationResult;
}
