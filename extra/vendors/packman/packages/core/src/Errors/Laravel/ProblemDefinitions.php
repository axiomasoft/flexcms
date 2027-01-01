<?php

declare(strict_types=1);

namespace Packman\Errors\Laravel;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Enums\CoreErrorCode;
use Packman\Errors\Exceptions\ProblemRegistryException;
use Packman\Errors\Internal\ProblemContribution;
use ReflectionClass;

/** Register during the owning service provider's register(), before the catalogue freezes at boot. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ProblemDefinitions
{
    /** @var array<string, array{stamp: string, parsed: array{package: ?string, owner: ?string, psr4: array<string, list<string>>}}> */
    private static array $manifestCache = [];

    /** @var array<class-string, string|false> */
    private static array $providerFiles = [];

    /**
     * Queue host contributions before first registry resolution, normally at the end of boot.
     * Register this hook before boot or any explicit resolution of the problem registry.
     *
     * @param  Closure(Application): void  $callback
     */
    public static function beforeFreeze(Application $app, Closure $callback): void
    {
        ProblemRegistration::forApplication($app)->defer($callback);
    }

    /** @param class-string<ProblemDefinitionProvider> $provider */
    public static function register(Application $app, string $composerManifest, string $provider): void
    {
        $binding = ProblemContribution::class.':'.$provider;

        if ($app->bound($binding)) {
            return;
        }

        ProblemRegistration::forApplication($app);

        ['package' => $package, 'owner' => $owner, 'psr4' => $prefixes] = self::loadManifest($composerManifest);

        $owned = false;
        $sourceRoots = [];

        foreach ($prefixes as $prefix => $directories) {
            if (! str_starts_with($provider, $prefix)) {
                continue;
            }

            $file = self::$providerFiles[$provider] ??= new ReflectionClass($provider)->getFileName();

            foreach ($directories as $directory) {
                $sourceRoots[] = $directory;
                $owned = $owned || ($file !== false && str_starts_with($file, $directory.DIRECTORY_SEPARATOR));
            }
        }

        if (! is_string($owner) || ! is_string($package) || preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/D', $owner) !== 1 || ! $owned) {
            throw new ProblemRegistryException(errorCode: CoreErrorCode::ForeignPrefix, diagnostic: 'ERROR-FOREIGN-OWNER');
        }

        $app->singleton($binding, static function (Application $app) use ($owner, $provider, $package, $sourceRoots): ProblemContribution {
            $urnPrefix = 'urn:packman:problem:';

            if ($app->bound(Repository::class)) {
                $configured = $app->make(Repository::class)->get('packman.errors.urn_prefix');

                if (is_string($configured) && $configured !== '') {
                    $urnPrefix = $configured;
                }
            }

            $instance = $app->bound($provider)
                ? $app->make($provider)
                : $app->make($provider, ['urnPrefix' => $urnPrefix]);

            if (! $instance instanceof ProblemDefinitionProvider) {
                throw new ProblemRegistryException(errorCode: CoreErrorCode::InvalidDefinition, diagnostic: 'ERROR-INVALID-PROVIDER');
            }

            return new ProblemContribution(owner: $owner, provider: $instance, package: $package, sourceRoots: $sourceRoots);
        });
        $app->tag([$binding], ProblemDefinitionProvider::class);
    }

    /**
     * @return array{package: ?string, owner: ?string, psr4: array<string, list<string>>}
     */
    private static function loadManifest(string $composerManifest): array
    {
        $canonical = realpath($composerManifest);
        $stamp = null;

        if ($canonical !== false) {
            clearstatcache(true, $canonical);
            $stat = @stat($canonical);

            if ($stat !== false) {
                $stamp = $stat['ino'].':'.$stat['mtime'].':'.$stat['size'];

                if ($stat['mtime'] >= time() - 1) {
                    $digest = @hash_file('xxh128', $canonical);

                    if ($digest !== false) {
                        $stamp .= ':'.$digest;
                    }
                }

                if (isset(self::$manifestCache[$canonical]) && self::$manifestCache[$canonical]['stamp'] === $stamp) {
                    return self::$manifestCache[$canonical]['parsed'];
                }
            }
        }

        $path = $canonical !== false ? $canonical : $composerManifest;
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $package = is_array($manifest) && is_string($manifest['name'] ?? null) ? $manifest['name'] : null;
        $autoload = is_array($manifest) && is_array($manifest['autoload'] ?? null) ? $manifest['autoload'] : [];
        $prefixes = is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : [];
        $extra = is_array($manifest) && is_array($manifest['extra'] ?? null) && is_array($manifest['extra']['packman'] ?? null)
            ? $manifest['extra']['packman']
            : [];
        $owner = self::resolveOwner($package, $extra);

        $psr4 = [];
        $manifestDir = dirname($path);

        foreach ($prefixes as $prefix => $paths) {
            if (! is_string($prefix)) {
                continue;
            }

            $directories = [];

            foreach ((array) $paths as $pathEntry) {
                $directory = is_string($pathEntry) ? realpath($manifestDir.'/'.$pathEntry) : false;

                if ($directory !== false) {
                    $directories[] = $directory;
                }
            }

            $psr4[$prefix] = $directories;
        }

        $parsed = [
            'package' => $package,
            'owner' => $owner,
            'psr4' => $psr4,
        ];

        if ($canonical !== false && $stamp !== null) {
            self::$manifestCache[$canonical] = [
                'stamp' => $stamp,
                'parsed' => $parsed,
            ];
        }

        return $parsed;
    }

    /** @param array<array-key, mixed> $extra */
    private static function resolveOwner(mixed $package, array $extra): ?string
    {
        if (is_string($extra['error-prefix'] ?? null) && $extra['error-prefix'] !== '') {
            return $extra['error-prefix'];
        }

        if (! is_string($package)) {
            return null;
        }

        if ($package === 'axiomasoft/packman') {
            return 'packman';
        }

        if (preg_match('~^[^/]+/packman-([a-z0-9-]+)$~', $package, $matches) === 1) {
            return $matches[1];
        }

        if (str_contains($package, '/')) {
            return explode('/', $package, 2)[1];
        }

        return null;
    }
}
