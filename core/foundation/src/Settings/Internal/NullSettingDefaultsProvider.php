<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Internal;

use Override;
use Packman\Attributes\Internal;
use Packman\Settings\Contracts\SettingDefaultsProviderInterface as SettingDefaultsProvider;

/**
 * Boxed-default: no manifest registry wired in — every key is undeclared
 * (no default) and non-sensitive.
 *
 * @internal
 */
#[Internal]
final class NullSettingDefaultsProvider implements SettingDefaultsProvider
{
    #[Override]
    public function defaultFor(string $namespace, string $key): mixed
    {
        return null;
    }

    #[Override]
    public function isSensitive(string $namespace, string $key): bool
    {
        return false;
    }
}
