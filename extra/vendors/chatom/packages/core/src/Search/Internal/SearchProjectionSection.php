<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

#[Internal]
final class SearchProjectionSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.search_projection';
    }

    public function settingsClass(): string
    {
        return SearchProjectionSettings::class;
    }

    public function compile(ConfigReader $config): SearchProjectionSettings
    {
        return new SearchProjectionSettings(
            $config->nullableString('destination', doc: 'Opt-in external Forum projection destination; requires a SearchProjectionDefinition. Independent of the read-only search driver.'),
            $config->int('generation', 1, 1, PHP_INT_MAX, doc: 'Monotonic destination index incarnation; never reuse an earlier generation.'),
        );
    }
}
