<?php

declare(strict_types=1);

namespace FlexCMS\Search\Integration\Intl\Projection\Internal;

use FlexCMS\Intl\Locale\Data\LocaleResolution;
use FlexCMS\Intl\Translation\Contracts\TranslationReader;
use FlexCMS\Intl\Translation\Data\LocalizedText;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LocalizedFieldProjector
{
    public function __construct(private TranslationReader $translations) {}

    public function project(LocalizedText $text, LocaleResolution $locale): ?string
    {
        $result = $this->translations->read(text: $text, locale: $locale);

        if (! in_array($result->status, ['found', 'available'], true) || $result->value === null) {
            return null;
        }

        return $result->value;
    }
}
