<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Laravel;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Config\ConfigCompiler;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\ConfigSectionRegistration;
use SensitiveParameter;

/**
 * The Laravel boundary for installation-wide configuration. Each section owns a
 * subtree, so installing an optional package never closes its siblings' schema.
 * Resolve once per application, after the host has merged its package defaults.
 */
final readonly class Configuration
{
    public function __construct(private Repository $repository) {}

    /** Compile a package's root and its nested sections together, with one diagnostic report. */
    public static function register(Application $app, ConfigSection $root, ConfigSection ...$children): void
    {
        self::group($app, $root->key(), $root, ...$children);
    }

    /** A root containing only sibling sections does not need an empty settings class. */
    public static function group(Application $app, string $path, ConfigSection $first, ConfigSection ...$others): void
    {
        $sections = [$first, ...array_values($others)];
        $binding = self::class.':'.$first->settingsClass();
        foreach ($sections as $section) {
            if ($section->key() !== $path && ! str_starts_with($section->key(), $path.'.')) {
                throw new LogicException("Section {$section->key()} must be nested under $path.");
            }
            $type = $section->settingsClass();
            self::provide($app, $type, static function (Application $app) use ($binding, $type): object {
                /** @var SettingsLookup $settings */
                $settings = $app->make($binding);

                return $settings->get($type);
            });
        }

        $app->singleton($binding, static function (Application $app) use ($sections, $path): SettingsLookup {
            $config = $app->make(self::class);
            // Reject malformed intermediate nodes, including explicit nulls, before defaults apply.
            $values = $config->section($path);
            foreach ($sections as $section) {
                if ($section->key() !== $path) {
                    $config->section($section->key());
                }
            }

            return self::compile($sections, $path, $values,
                $app->bound('env') ? $app->environment() : 'production');
        });

        // Resolving any member compiles the entire group. A validator per child
        // would repeat the same diagnostic report for every invalid group.
        self::validateWithDoctor($app, $first->settingsClass());
    }

    /**
     * Domain parsers can validate interdependent fields and produce richer types.
     * They share the same root validation and lifetime as declarative sections.
     *
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @param  Closure(array<string, mixed>): T  $parse
     */
    public static function bind(Application $app, string $path, string $type, Closure $parse): void
    {
        self::provide($app, $type, static function (Application $app) use ($path, $type, $parse): object {
            $options = $parse($app->make(self::class)->section($path));
            if (! $options instanceof $type) {
                throw new LogicException("Configuration for $path must produce $type.");
            }

            return $options;
        });
        self::validateWithDoctor($app, $type);
    }

    /**
     * @param  class-string  $type
     * @param  Closure(Application): object  $factory
     */
    private static function provide(Application $app, string $type, Closure $factory): void
    {
        if ($app->bound($type)) {
            throw new LogicException("Multiple configuration bindings for $type.");
        }

        $app->singletonIf(self::class);
        $app->singleton($type, $factory);
    }

    /** @param class-string $type */
    private static function validateWithDoctor(Application $app, string $type): void
    {
        ConfigSectionRegistration::registerValidator($app, $type, static function () use ($app, $type): void {
            $app->make($type);
        });
    }

    /** @return array<string, mixed> */
    private function section(string $path): array
    {
        $node = $this->repository->all();
        $prefix = '';
        foreach (explode('.', $path) as $segment) {
            $prefix = $prefix === '' ? $segment : $prefix.'.'.$segment;
            if (! array_key_exists($segment, $node)) {
                return [];
            }
            $node = $node[$segment];
            if (! is_array($node)) {
                throw InvalidConfiguration::forMessage("$prefix must be a configuration map.");
            }
        }

        foreach ($node as $key => $_) {
            if (! is_string($key) || $key === '') {
                throw InvalidConfiguration::forMessage("$path requires non-empty string keys.");
            }
        }

        /** @var array<string, mixed> $node */
        return $node;
    }

    /**
     * @param  list<ConfigSection>  $sections
     * @param  array<string, mixed>  $values
     */
    private static function compile(array $sections, string $path, #[SensitiveParameter] array $values, string $environment): SettingsLookup
    {
        // Keep the full diagnostic path without passing unrelated or secret roots to the compiler.
        foreach (array_reverse(explode('.', $path)) as $segment) {
            $values = [$segment => $values];
        }

        return (new ConfigCompiler)->compile(
            $sections,
            $values,
            new CompileContext($environment, '', [], null, allowUnsafe: false),
        );
    }
}
