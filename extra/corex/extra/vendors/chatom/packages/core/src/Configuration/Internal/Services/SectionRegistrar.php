<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Laravel\ConfigSectionRegistration;

/**
 * Registers sections in ServiceProvider::register(): tags the section for the loader and binds its
 * settings class to the compiled definitions. Settings are resolved per call from the one immutable
 * RuntimeDefinitions instance, so resetting that instance (tests) resets every settings object.
 * Core sections are tagged here; plugin sections come from the compiled plugin graph and only get their settings
 * binding (bindSettings()).
 */
#[Internal]
final class SectionRegistrar
{
    public const string TAG = 'chatom.config-sections';

    private const string REGISTERED = 'chatom.config-sections.registered';

    /** Registering a section class twice (a provider registered again) is a no-op, not a second section. @param class-string ...$sections */
    public static function register(Application $app, string ...$sections): void
    {
        $registered = $app->bound(self::REGISTERED) ? $app->make(self::REGISTERED) : [];

        if (! is_array($registered)) {
            throw new InvalidArgumentException('Invalid registered config sections.');
        }

        foreach ($sections as $class) {
            if (isset($registered[$class])) {
                continue;
            }

            if (! is_a($class, ConfigSection::class, true)) {
                throw new InvalidArgumentException("{$class} is not a ConfigSection.");
            }
            ConfigSectionRegistration::register($app, $class);
            $settings = (new $class)->settingsClass();
            $app->tag([$class], self::TAG);
            $app->bind($settings, static fn (Application $app): object => $app->make(RuntimeDefinitions::class)->get($settings));
            $registered[$class] = true;
        }

        $app->instance(self::REGISTERED, $registered);
    }

    /** Bind each section's settings class to the current definitions without tagging the section. @param class-string ...$sections */
    public static function bindSettings(Application $app, string ...$sections): void
    {
        foreach ($sections as $class) {
            if (! is_a($class, ConfigSection::class, true)) {
                throw new InvalidArgumentException("{$class} is not a ConfigSection.");
            }
            $settings = (new $class)->settingsClass();

            if (! $app->bound($settings)) {
                $app->bind($settings, static fn (Application $app): object => $app->make(RuntimeDefinitions::class)->get($settings));
            }
        }
    }
}
