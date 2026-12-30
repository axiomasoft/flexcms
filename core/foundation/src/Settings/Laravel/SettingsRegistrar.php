<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Laravel;

use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Settings\Contracts\SettingsRepository;
use FlexCMS\Foundation\Settings\Internal\NullSettingDefaultsProvider;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfiguredImplementation;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Settings\Contracts\SettingDefaultsProviderInterface as SettingDefaultsProvider;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SettingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->extend(SettingDefaultsProvider::class, self::resolveDefaults(...));
        $app->singleton(SettingsRepository::class, static fn (Application $app): SettingsRepository => ConfiguredImplementation::resolve(app: $app, contract: SettingsRepository::class, implementation: $app->make(CoreOptions::class)->settingsRepository));
    }

    #[Override]
    public function boot(Application $app): void {}

    private static function resolveDefaults(SettingDefaultsProvider $defaults, Application $app): SettingDefaultsProvider
    {
        $implementation = $app->make(CoreOptions::class)->settingDefaultsProvider;

        return $implementation === NullSettingDefaultsProvider::class
            ? $defaults
            : ConfiguredImplementation::resolve(app: $app, contract: SettingDefaultsProvider::class, implementation: $implementation);
    }
}
