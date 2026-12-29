<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Sections;

use Chatom\Configuration\Internal\Settings\UnsafeSettings;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

/**
 * The key is consumed here for the schema and the closed-key check; the compiler reads the same value
 * through CompileContext::$allowUnsafe (DefinitionsLoader) because the guard runs after all sections.
 */
#[Internal]
final class UnsafeSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.unsafe';
    }

    public function settingsClass(): string
    {
        return UnsafeSettings::class;
    }

    public function compile(ConfigReader $config): UnsafeSettings
    {
        return new UnsafeSettings(
            allowInProduction: $config->bool('allow_in_production', false, doc: 'Accept settings that switch safety limits off (unsafe_unbounded) in production.'),
        );
    }
}
