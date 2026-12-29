<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use RuntimeException;

require_once __DIR__.'/EditionDistBuilder.php';

/**
 * Generates deterministic `editions/{cms,store,store-enterprise,agency}/composer.lock`
 * and updates `config/platform/{origins.json,repository.sha256,locks.json}` 100% offline.
 */
final class LockEditions
{
    /** @var list<string> */
    public const array EDITIONS = [
        'cms',
        'store',
        'store-enterprise',
        'agency',
    ];

    /** @var list<string> */
    private const array CONTENT_HASH_KEYS = [
        'name',
        'version',
        'require',
        'require-dev',
        'conflict',
        'replace',
        'provide',
        'minimum-stability',
        'prefer-stable',
        'repositories',
        'extra',
    ];

    public static function run(string $repoRoot): void
    {
        $repoRoot = rtrim($repoRoot, '/');
        $tmpDist = sys_get_temp_dir().'/flexcms-lock-dist-'.bin2hex(random_bytes(5));
        mkdir($tmpDist, 0755, true);

        try {
            $dist = EditionDistBuilder::build($repoRoot, $tmpDist);
            $configDir = $repoRoot.'/config/platform';

            $originsJson = json_encode($dist['origins'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
            file_put_contents($configDir.'/origins.json', $originsJson);
            file_put_contents($configDir.'/repository.sha256', $dist['repositorySha256']."\n");

            $rootLockRaw = file_get_contents($repoRoot.'/composer.lock');
            if ($rootLockRaw === false) {
                throw new RuntimeException('Unreadable root composer.lock');
            }
            $rootLock = json_decode($rootLockRaw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($rootLock)) {
                throw new RuntimeException('Invalid root composer.lock');
            }

            /** @var array<string, array<string, mixed>> $pool */
            $pool = [];
            /** @var array<string, array<string, mixed>> $devPool */
            $devPool = [];

            foreach (is_array($rootLock['packages'] ?? null) ? $rootLock['packages'] : [] as $pkg) {
                if (! is_array($pkg) || ! is_string($pkg['name'] ?? null)) {
                    continue;
                }
                /** @var array<string, mixed> $pkg */
                $pkgName = $pkg['name'];
                $pool[$pkgName] = $pkg;
            }
            foreach (is_array($rootLock['packages-dev'] ?? null) ? $rootLock['packages-dev'] : [] as $pkg) {
                if (! is_array($pkg) || ! is_string($pkg['name'] ?? null)) {
                    continue;
                }
                /** @var array<string, mixed> $pkg */
                $pkgName = $pkg['name'];
                $devPool[$pkgName] = $pkg;
            }

            // Override local packages with normalized offline dist entries (zip, file:///dist/<sha256>.zip).
            foreach ($dist['packages'] as $pkgName => $versions) {
                $first = reset($versions);
                if (! is_array($first)) {
                    continue;
                }
                $pool[$pkgName] = self::toLockEntry($first, $pkgName);
            }

            /** @var array<string, list<string>> $providedMap */
            $providedMap = [];
            foreach ([$pool, $devPool] as $sourcePool) {
                foreach ($sourcePool as $pkgName => $entry) {
                    if (! is_string($pkgName)) {
                        continue;
                    }
                    foreach (['provide', 'replace'] as $field) {
                        $map = is_array($entry[$field] ?? null) ? $entry[$field] : [];
                        foreach (array_keys($map) as $virtual) {
                            if (is_string($virtual)) {
                                $providedMap[$virtual][] = $pkgName;
                            }
                        }
                    }
                }
            }

            /** @var array<string, array<string, mixed>> $pool */
            /** @var array<string, array<string, mixed>> $devPool */
            /** @var array<string, list<string>> $providedMap */
            /** @var array<string, string> $locks */
            $locks = [];
            foreach (self::EDITIONS as $edition) {
                $editionDir = $repoRoot.'/editions/'.$edition;
                $composerRaw = file_get_contents($editionDir.'/composer.json');
                if ($composerRaw === false) {
                    throw new RuntimeException("Missing composer.json for edition {$edition}");
                }
                $composerData = json_decode($composerRaw, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($composerData)) {
                    throw new RuntimeException("Invalid composer.json for edition {$edition}");
                }
                /** @var array<string, mixed> $composerData */
                $prodClosure = self::resolveClosure(
                    seeds: array_keys(is_array($composerData['require'] ?? null) ? $composerData['require'] : []),
                    primaryPool: $pool,
                    fallbackPool: [],
                    providedMap: $providedMap,
                    exclude: [],
                );

                $devClosure = self::resolveClosure(
                    seeds: array_keys(is_array($composerData['require-dev'] ?? null) ? $composerData['require-dev'] : []),
                    primaryPool: $devPool,
                    fallbackPool: $pool,
                    providedMap: $providedMap,
                    exclude: array_fill_keys(array_keys($prodClosure), true),
                );

                $platform = self::extractPlatform($composerData['require'] ?? []);
                $platformDev = self::extractPlatform($composerData['require-dev'] ?? []);

                $lockData = [
                    '_readme' => [
                        'This file locks the dependencies of your project to a known state',
                        'Read more about it at https://getcomposer.org/doc/01-basic-usage.md#installing-dependencies',
                        'This file is @generated automatically',
                    ],
                    'content-hash' => self::contentHash($composerData),
                    'packages' => array_values($prodClosure),
                    'packages-dev' => array_values($devClosure),
                    'aliases' => [],
                    'minimum-stability' => 'stable',
                    'stability-flags' => new \stdClass,
                    'prefer-stable' => true,
                    'prefer-lowest' => false,
                    'platform' => $platform === [] ? new \stdClass : $platform,
                    'platform-dev' => $platformDev === [] ? new \stdClass : $platformDev,
                    'plugin-api-version' => is_string($rootLock['plugin-api-version'] ?? null) ? $rootLock['plugin-api-version'] : '2.9.0',
                ];

                $lockBytes = json_encode($lockData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                $lockPath = $editionDir.'/composer.lock';
                file_put_contents($lockPath, $lockBytes);
                $locks[$edition] = hash('sha256', $lockBytes);
                echo sprintf(
                    "Locked editions/%s: packages=%d packages-dev=%d sha256=%s\n",
                    $edition,
                    count($prodClosure),
                    count($devClosure),
                    $locks[$edition],
                );
            }

            ksort($locks, SORT_STRING);
            file_put_contents(
                $configDir.'/locks.json',
                json_encode($locks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
            );
        } finally {
            self::removeDir($tmpDist);
        }
    }

    /**
     * @param  array<string, mixed>  $distEntry
     * @return array<string, mixed>
     */
    private static function toLockEntry(array $distEntry, string $name): array
    {
        $license = $distEntry['license'] ?? 'MIT';
        $entry = [
            'name' => $name,
            'version' => is_string($distEntry['version'] ?? null) ? $distEntry['version'] : '0.0.0',
            'dist' => $distEntry['dist'] ?? [],
            'require' => is_array($distEntry['require'] ?? null) ? $distEntry['require'] : [],
        ];
        if (is_array($distEntry['require-dev'] ?? null) && $distEntry['require-dev'] !== []) {
            $entry['require-dev'] = $distEntry['require-dev'];
        }
        if (is_array($distEntry['provide'] ?? null) && $distEntry['provide'] !== []) {
            $entry['provide'] = $distEntry['provide'];
        }
        if (is_array($distEntry['replace'] ?? null) && $distEntry['replace'] !== []) {
            $entry['replace'] = $distEntry['replace'];
        }
        if (is_array($distEntry['suggest'] ?? null) && $distEntry['suggest'] !== []) {
            $entry['suggest'] = $distEntry['suggest'];
        }
        $entry['type'] = is_string($distEntry['type'] ?? null) ? $distEntry['type'] : 'library';
        if (is_array($distEntry['extra'] ?? null) && $distEntry['extra'] !== []) {
            $entry['extra'] = $distEntry['extra'];
        }
        $entry['autoload'] = is_array($distEntry['autoload'] ?? null) ? $distEntry['autoload'] : [];
        $entry['license'] = is_array($license) ? $license : [(string) $license];
        if (is_array($distEntry['authors'] ?? null) && $distEntry['authors'] !== []) {
            $entry['authors'] = $distEntry['authors'];
        }
        if (is_string($distEntry['description'] ?? null) && $distEntry['description'] !== '') {
            $entry['description'] = $distEntry['description'];
        }
        if (is_array($distEntry['keywords'] ?? null) && $distEntry['keywords'] !== []) {
            $entry['keywords'] = $distEntry['keywords'];
        }
        if (is_array($distEntry['bin'] ?? null) && $distEntry['bin'] !== []) {
            $entry['bin'] = $distEntry['bin'];
        }
        ksort($entry, SORT_STRING);

        return $entry;
    }

    /**
     * @param  list<int|string>  $seeds
     * @param  array<string, array<string, mixed>>  $primaryPool
     * @param  array<string, array<string, mixed>>  $fallbackPool
     * @param  array<string, list<string>>  $providedMap
     * @param  array<string, true>  $exclude
     * @return array<string, array<string, mixed>>
     */
    private static function resolveClosure(
        array $seeds,
        array $primaryPool,
        array $fallbackPool,
        array $providedMap,
        array $exclude,
    ): array {
        $resolved = [];
        $queue = [];
        foreach ($seeds as $seed) {
            if (is_string($seed) && self::isPackageName($seed)) {
                $queue[] = $seed;
            }
        }

        $visited = $exclude;
        while ($queue !== []) {
            $name = array_shift($queue);
            if (isset($visited[$name])) {
                continue;
            }

            $entry = $primaryPool[$name] ?? $fallbackPool[$name] ?? null;
            if ($entry === null) {
                $providers = $providedMap[$name] ?? [];
                $matched = null;
                foreach ($providers as $providerName) {
                    if (isset($visited[$providerName])) {
                        $matched = $providerName;
                        break;
                    }
                    if (isset($primaryPool[$providerName]) || isset($fallbackPool[$providerName])) {
                        $queue[] = $providerName;
                        $matched = $providerName;
                        break;
                    }
                }
                if ($matched === null) {
                    throw new RuntimeException("Unable to resolve package '{$name}' from local pools.");
                }
                $visited[$name] = true;

                continue;
            }

            $visited[$name] = true;
            $resolved[$name] = $entry;

            $req = is_array($entry['require'] ?? null) ? $entry['require'] : [];
            foreach (array_keys($req) as $dep) {
                if (is_string($dep) && self::isPackageName($dep) && ! isset($visited[$dep])) {
                    $queue[] = $dep;
                }
            }
        }

        ksort($resolved, SORT_STRING);

        return $resolved;
    }

    private static function isPackageName(string $name): bool
    {
        return str_contains($name, '/');
    }

    /**
     * @return array<string, string>
     */
    private static function extractPlatform(mixed $require): array
    {
        if (! is_array($require)) {
            return [];
        }
        $platform = [];
        foreach ($require as $name => $constraint) {
            if (is_string($name) && is_string($constraint) && ! str_contains($name, '/')) {
                $platform[$name] = $constraint;
            }
        }
        ksort($platform, SORT_STRING);

        return $platform;
    }

    /**
     * Exact algorithm from Composer\Package\Locker::getContentHash().
     *
     * @param  array<string, mixed>  $composerData
     */
    public static function contentHash(array $composerData): string
    {
        $relevant = [];
        foreach (self::CONTENT_HASH_KEYS as $key) {
            if (array_key_exists($key, $composerData)) {
                $relevant[$key] = $composerData[$key];
            }
        }
        ksort($relevant, SORT_STRING);

        return md5(json_encode($relevant, JSON_THROW_ON_ERROR));
    }

    private static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    LockEditions::run(dirname(__DIR__, 2));
}
