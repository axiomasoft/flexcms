<?php

declare(strict_types=1);

namespace Flex\Search\Integration\Intl\Internal;

use Flex\Intl\Locale\Data\LocaleResolution;
use Flex\Intl\Translation\Contracts\TranslationReader;
use Flex\Intl\Translation\Data\LocalizedText;
use Flex\Intl\Translation\Data\TranslationResult;
use Flex\Search\Integration\Intl\Contracts\SavedViewLabelReader;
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
