<?php

declare(strict_types=1);

namespace Flex\Foundation\Config\Laravel;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Config\ConfigCompiler;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\CompileContext;
use Packman\Config\Exceptions\InvalidConfiguration;
use SensitiveParameter;

/**
 * The Laravel boundary for installation-wide configuration. Each section owns a
 * subtree, so installing an optional package never closes its siblings' schema.
 * Resolve once per application, after the host has merged its package defaults.
 */
final readonly class Configuration
{
    public function __construct(private Repository $repository) {}

    public static function register(Application $app, ConfigSection ...$sections): void
    {
        foreach ($sections as $section) {
            self::bind($app, $section->key(), $section->settingsClass(),
                static fn (array $values): object => self::compile($section, $values, $app->bound('env') ? $app->environment() : 'production'));
        }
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
        if ($app->bound($type)) {
            throw new LogicException("Multiple configuration bindings for $type.");
        }

        $app->singletonIf(self::class);
        $app->singleton($type, static function (Application $app) use ($path, $type, $parse): object {
            $options = $parse($app->make(self::class)->section($path));
            if (! $options instanceof $type) {
                throw new LogicException("Configuration for $path must produce $type.");
            }

            return $options;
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

    /** @param array<string, mixed> $values */
    private static function compile(ConfigSection $section, #[SensitiveParameter] array $values, string $environment): object
    {
        // Keep the full diagnostic path without passing unrelated or secret roots to the compiler.
        foreach (array_reverse(explode('.', $section->key())) as $segment) {
            $values = [$segment => $values];
        }

        return (new ConfigCompiler)->compile(
            [$section],
            $values,
            new CompileContext($environment, '', [], null, allowUnsafe: false),
        )->get($section->settingsClass());
    }
}
