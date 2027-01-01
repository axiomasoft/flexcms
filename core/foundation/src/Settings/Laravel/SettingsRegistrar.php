<?php

declare(strict_types=1);

namespace Flex\Foundation\Settings\Laravel;

use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Config\Data\SettingsOptions;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\Contracts\SettingsRepository;
use Flex\Foundation\Settings\Internal\NullSettingDefaultsProvider;
use Flex\Foundation\Settings\SettingsSchemaRegistry;
use Flex\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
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
        $app->singletonIf(SettingsSchemaRegistry::class, static fn (Application $app): SettingsSchemaRegistry => new SettingsSchemaRegistry($app->make(SettingsOptions::class)->envLocked));
        $app->singletonIf(SettingsSecretCipher::class, static function (Application $app): SettingsSecretCipher {
            $settings = $app->make(SettingsOptions::class);

            return new SettingsSecretCipher($settings->activeKid, $settings->keys);
        });
        $app->singletonIf(CascadeSettingsStore::class, static fn (Application $app): CascadeSettingsStore => new CascadeSettingsStore(
            connection: $app->make(DatabaseManager::class),
            schemas: $app->make(SettingsSchemaRegistry::class),
            cipher: self::resolveOptionalCipher($app),
        ));
    }

    #[Override]
    public function boot(Application $app): void {}

    private static function resolveOptionalCipher(Application $app): ?SettingsSecretCipher
    {
        if ($app->resolved(SettingsSecretCipher::class)) {
            return $app->make(SettingsSecretCipher::class);
        }

        return $app->make(SettingsOptions::class)->keys === [] ? null : $app->make(SettingsSecretCipher::class);
    }

    private static function resolveDefaults(SettingDefaultsProvider $defaults, Application $app): SettingDefaultsProvider
    {
        $implementation = $app->make(CoreOptions::class)->settingDefaultsProvider;

        return $implementation === NullSettingDefaultsProvider::class
            ? $defaults
            : ConfiguredImplementation::resolve(app: $app, contract: SettingDefaultsProvider::class, implementation: $implementation);
    }
}
