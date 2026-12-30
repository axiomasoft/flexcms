<?php

declare(strict_types=1);

namespace FlexCMS\Search\Integration\Intl\Internal;

use FlexCMS\Intl\Locale\Data\LocaleResolution;
use FlexCMS\Intl\Translation\Contracts\TranslationReader;
use FlexCMS\Intl\Translation\Data\LocalizedText;
use FlexCMS\Intl\Translation\Data\TranslationResult;
use FlexCMS\Search\Integration\Intl\Contracts\SavedViewLabelReader;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SqlSavedViewLabelReader implements SavedViewLabelReader
{
    public function __construct(private TranslationReader $translations) {}

    #[Override]
    public function read(array $localizedName, LocaleResolution $locale): TranslationResult
    {
        if ($localizedName === []) {
            return new TranslationResult(status: 'invalid', value: null, usedLocale: null, wasFallback: false);
        }

        return $this->translations->read(
            text: new LocalizedText(declaredField: 'saved_view.name', schemaHash: 'saved-view/1', map: $localizedName),
            locale: $locale,
        );
    }
}
