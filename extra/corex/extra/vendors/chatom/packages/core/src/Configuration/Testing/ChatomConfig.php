<?php

declare(strict_types=1);

namespace Chatom\Configuration\Testing;

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\CompileJournal;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\DefinitionsReset;
use Chatom\Configuration\Internal\Services\JournalingConfigReader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Foundation\Auth\User;
use LogicException;
use Packman\Attributes\Api;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Data\CompileContext;

/**
 * Change chatom configuration inside a test after the application booted. chatom compiles its config
 * once per application, so a bare config([...]) after boot has no effect; these helpers write the config
 * and drop the compiled definitions so the next resolution sees the new values (invalid values throw).
 */
#[Api(since: '1.0')]
final class ChatomConfig
{
    /** @param array<string, mixed> $values dotted key => value, as for config([...]) */
    public static function override(array $values): void
    {
        $app = Container::getInstance();
        $app->make('config')->set($values);
        $app->make(DefinitionsReset::class)->reset();
    }

    public static function set(string $key, mixed $value): void
    {
        self::override([$key => $value]);
    }

    /** @return list<class-string> */
    public static function actorProviders(): array
    {
        return resolve(ActorSettings::class)->providers;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function encodeFixture(array $value): array
    {
        $encoded = (new DefinitionsCodec)->encode($value);

        if (! is_array($encoded)) {
            throw new LogicException('Invalid encoded fixture declarations.');
        }

        return $encoded;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function decodeFixture(array $value): array
    {
        $decoded = (new DefinitionsCodec)->decode($value);

        if (! is_array($decoded)) {
            throw new LogicException('Invalid decoded fixture declarations.');
        }

        return $decoded;
    }

    /** Rebind the original runtime factory after fixture plugin declarations change. */
    public static function resetFixtures(ContainerContract $container): void
    {
        if (! $container instanceof Container) {
            throw new LogicException('Fixture plugins require a Laravel container.');
        }
        $binding = $container->getBindings()[RuntimeDefinitions::class];
        $container->offsetUnset(RuntimeDefinitions::class);

        if (! is_array($binding) || ! $binding['concrete'] instanceof Closure && ! is_string($binding['concrete']) || ! is_bool($binding['shared'])) {
            throw new LogicException('Invalid runtime definitions binding.');
        }
        $container->bind(RuntimeDefinitions::class, $binding['concrete'], $binding['shared']);
    }

    /**
     * @param  callable(ConfigReader): object  $factory
     * @param  array<string, mixed>  $values
     */
    public static function compileFixture(callable $factory, array $values): object
    {
        $journal = new CompileJournal;
        $reader = new JournalingConfigReader('fixture', $values, $journal,
            new CompileContext('testing', 'testing', ['testing'], User::class, false));
        /** @var object $definition */
        $definition = $factory($reader);

        if ($journal->problems() !== []) {
            throw InvalidConfigurationException::fromProblems($journal->problems());
        }

        return $definition;
    }
}
