<?php

declare(strict_types=1);

namespace Flex\Intl\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class FormattingSection implements ConfigSection
{
    public function key(): string
    {
        return 'flex-intl.formatting';
    }

    public function settingsClass(): string
    {
        return FormattingOptions::class;
    }

    public function compile(ConfigReader $config): FormattingOptions
    {
        return new FormattingOptions($config->bool('icu_enabled', extension_loaded('intl')));
    }
}
