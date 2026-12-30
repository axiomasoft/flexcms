<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings\Laravel;

use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Foundation\Settings\Contracts\SettingsRepository;
use FlexCMS\Foundation\Settings\Internal\NullSettingDefaultsProvider;
use FlexCMS\Foundation\Settings\SettingsSchemaRegistry;
use FlexCMS\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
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
        $app->singletonIf(SettingsSchemaRegistry::class, static function (Application $app): SettingsSchemaRegistry {
            $raw = $app->bound('config')
                ? $app->make(ConfigRepository::class)->get('settings.env_locked', [])
                : [];

            /** @var list<string> $envLocked */
            $envLocked = [];
            if (is_array($raw)) {
                foreach ($raw as $key) {
                    if (is_string($key) && $key !== '') {
                        $envLocked[] = $key;
                    }
                }
            }

            return new SettingsSchemaRegistry($envLocked);
        });
        $app->singletonIf(SettingsSecretCipher::class, static function (Application $app): SettingsSecretCipher {
            $activeKid = 'k1';
            /** @var array<string, string> $keys */
            $keys = [];
            if ($app->bound('config')) {
                $config = $app->make(ConfigRepository::class);
                $configuredKid = $config->get('settings.active_kid', 'k1');
                if (is_string($configuredKid) && $configuredKid !== '') {
                    $activeKid = $configuredKid;
                }
                $keys = self::configuredKeys($config->get('settings.keys', []));
            }

            return new SettingsSecretCipher($activeKid, $keys);
        });
        $app->singletonIf(CascadeSettingsStore::class, static fn (Application $app): CascadeSettingsStore => new CascadeSettingsStore(
            connection: $app->make(DatabaseManager::class)->connection(),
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

        if (! $app->bound('config')) {
            return null;
        }

        $keys = self::configuredKeys($app->make(ConfigRepository::class)->get('settings.keys', []));

        return $keys === [] ? null : $app->make(SettingsSecretCipher::class);
    }

    /** @return array<string, string> */
    private static function configuredKeys(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, string> $keys */
        $keys = [];
        foreach ($raw as $kid => $value) {
            if (is_string($kid) && $kid !== '' && is_string($value) && $value !== '') {
                $keys[$kid] = $value;
            }
        }

        return $keys;
    }

    private static function resolveDefaults(SettingDefaultsProvider $defaults, Application $app): SettingDefaultsProvider
    {
        $implementation = $app->make(CoreOptions::class)->settingDefaultsProvider;

        return $implementation === NullSettingDefaultsProvider::class
            ? $defaults
            : ConfiguredImplementation::resolve(app: $app, contract: SettingDefaultsProvider::class, implementation: $implementation);
    }
}
