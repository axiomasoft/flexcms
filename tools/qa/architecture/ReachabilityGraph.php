<?php

declare(strict_types=1);

namespace FlexQa\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Shared class-reference reachability graph used by both
 * `CompositionReachabilityArchTest` and `tools/qa/architecture.php`.
 */
final class ReachabilityGraph
{
    /**
     * Returns sorted unreachable `\Internal\` class FQNs in shipped edition modules.
     *
     * @param  ?list<string>  $packageFilter  Optional list of package dirs (e.g. `packages/content`) to include; null includes all.
     * @return list<string>
     */
    public static function unreachableInternal(string $root, bool $exemptImplements = true, ?array $packageFilter = null): array
    {
        $manifests = self::packageManifests($root);
        $shippedDirs = $packageFilter === null
            ? array_fill_keys(array_keys($manifests), true)
            : array_fill_keys($packageFilter, true);

        $graph = self::build($root, $manifests);
        $seeds = $graph['seeds'];

        foreach ($graph['classToFile'] as $fqn => $file) {
            if (! str_contains($fqn, '\\Internal\\')) {
                $seeds[$fqn] = true;
            } elseif ($exemptImplements && preg_match('/\bimplements\s+/', $graph['fileText'][$file]) === 1) {
                // Temporary exemption until CA-06 deletes unreferenced files and CA-07 closes the remaining 3.
                $seeds[$fqn] = true;
            }
        }

        $visited = self::traverse($seeds, $graph['adjacency']);
        $unreached = [];
        foreach ($graph['classToFile'] as $fqn => $file) {
            if (isset($visited[$fqn])) {
                continue;
            }
            $pkgDir = self::packageDir($root, $file);
            if (isset($shippedDirs[$pkgDir])) {
                $unreached[] = $fqn;
            }
        }
        sort($unreached, SORT_STRING);

        return $unreached;
    }

    /**
     * Reports all PHP files in `core/*`, `packages/*`, and `app/` unreachable from real entry seeds
     * (without treating arbitrary non-Internal classes or `implements` as roots).
     *
     * Buckets are disjoint: `testing` (`core/testing`), `apiSpi` (`#[Api]` or `#[Spi]`), and `regular`.
     *
     * @return array{
     *     summary: array{
     *         files: int,
     *         loc: int,
     *         apiSpi: array{files: int, loc: int},
     *         testing: array{files: int, loc: int},
     *     },
     *     packages: array<string, array{
     *         files: int,
     *         loc: int,
     *         apiSpi: array{files: int, loc: int},
     *         testing: array{files: int, loc: int},
     *     }>,
     *     files: list<string>,
     * }
     */
    public static function reportUnreachable(string $root): array
    {
        $manifests = self::packageManifests($root);
        $graph = self::build($root, $manifests);
        $seeds = $graph['seeds'];

        // Application entry points outside core/* and packages/* are roots when reporting.
        foreach ($graph['classToFile'] as $fqn => $file) {
            $rel = self::relPath($root, $file);
            if (str_starts_with($rel, 'app/')) {
                $seeds[$fqn] = true;
            }
        }

        $visited = self::traverse($seeds, $graph['adjacency']);

        $summary = [
            'files' => 0,
            'loc' => 0,
            'apiSpi' => ['files' => 0, 'loc' => 0],
            'testing' => ['files' => 0, 'loc' => 0],
        ];
        $packages = [];
        $regularFiles = [];

        foreach ($graph['fileToClasses'] as $file => $classes) {
            $reachable = false;
            foreach ($classes as $fqn) {
                if (isset($visited[$fqn])) {
                    $reachable = true;
                    break;
                }
            }
            if ($reachable) {
                continue;
            }

            $rel = self::relPath($root, $file);
            $pkg = self::packageDir($root, $file);
            $txt = $graph['fileText'][$file];
            $loc = $txt === '' ? 0 : substr_count($txt, "\n") + (str_ends_with($txt, "\n") ? 0 : 1);

            $packages[$pkg] ??= [
                'files' => 0,
                'loc' => 0,
                'apiSpi' => ['files' => 0, 'loc' => 0],
                'testing' => ['files' => 0, 'loc' => 0],
            ];

            if ($pkg === 'core/testing') {
                $packages[$pkg]['testing']['files']++;
                $packages[$pkg]['testing']['loc'] += $loc;
                $summary['testing']['files']++;
                $summary['testing']['loc'] += $loc;
            } elseif (preg_match('/#\[\s*(?:\\\\?Packman\\\\Attributes\\\\)?(?:Api|Spi)\b/', $txt) === 1) {
                $packages[$pkg]['apiSpi']['files']++;
                $packages[$pkg]['apiSpi']['loc'] += $loc;
                $summary['apiSpi']['files']++;
                $summary['apiSpi']['loc'] += $loc;
            } else {
                $packages[$pkg]['files']++;
                $packages[$pkg]['loc'] += $loc;
                $summary['files']++;
                $summary['loc'] += $loc;
                $regularFiles[] = $rel;
            }
        }

        ksort($packages, SORT_STRING);
        sort($regularFiles, SORT_STRING);

        return [
            'summary' => $summary,
            'packages' => $packages,
            'files' => $regularFiles,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $manifests
     * @return array{
     *     classToFile: array<string, string>,
     *     fileToClasses: array<string, list<string>>,
     *     fileText: array<string, string>,
     *     adjacency: array<string, array<string, true>>,
     *     seeds: array<string, true>,
     * }
     */
    private static function build(string $root, array $manifests): array
    {
        $srcFiles = [
            ...self::phpFiles($root.'/app'),
            ...self::globFiles($root.'/core/*/src'),
            ...self::globFiles($root.'/packages/*/src'),
        ];
        sort($srcFiles, SORT_STRING);

        /** @var array<string, string> $classToFile */
        $classToFile = [];
        /** @var array<string, list<string>> $fileToClasses */
        $fileToClasses = [];
        /** @var array<string, array<string, string>> $nsClasses */
        $nsClasses = [];
        /** @var array<string, string> $fileText */
        $fileText = [];

        foreach ($srcFiles as $file) {
            $txt = (string) file_get_contents($file);
            $fileText[$file] = $txt;
            $ns = preg_match('/^\s*namespace\s+([^;]+);/m', $txt, $m) === 1 ? trim($m[1]) : '';
            if (preg_match_all('/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $txt, $matches) > 0) {
                foreach ($matches[1] as $shortName) {
                    $fqn = $ns !== '' ? $ns.'\\'.$shortName : $shortName;
                    $classToFile[$fqn] = $file;
                    $fileToClasses[$file][] = $fqn;
                    $nsClasses[$ns][$shortName] = $fqn;
                }
            }
        }

        /** @var array<string, array<string, true>> $adjacency */
        $adjacency = [];
        foreach ($fileText as $file => $txt) {
            $ns = preg_match('/^\s*namespace\s+([^;]+);/m', $txt, $m) === 1 ? trim($m[1]) : '';
            $refs = self::extractRefs($txt, $ns, $classToFile, $nsClasses);
            foreach ($fileToClasses[$file] ?? [] as $fqn) {
                $adjacency[$fqn] = $refs;
            }
        }

        /** @var array<string, true> $seeds */
        $seeds = [];
        foreach ($manifests as $manifest) {
            $extra = self::arrayField($manifest, 'extra');
            foreach (self::stringList(self::arrayField($extra, 'laravel')['providers'] ?? []) as $provider) {
                if (isset($classToFile[$provider])) {
                    $seeds[$provider] = true;
                }
            }
            $moduleClass = self::arrayField($extra, 'packman')['module'] ?? null;
            if (is_string($moduleClass) && isset($classToFile[$moduleClass])) {
                $seeds[$moduleClass] = true;
            }
        }

        $seedFiles = [
            ...self::globFiles($root.'/core/*/database/migrations'),
            ...self::globFiles($root.'/packages/*/database/migrations'),
            ...self::globFiles($root.'/core/*/routes'),
            ...self::globFiles($root.'/packages/*/routes'),
            ...self::globFiles($root.'/core/*/config'),
            ...self::globFiles($root.'/packages/*/config'),
            ...self::globFiles($root.'/core/*/blocks'),
            ...self::globFiles($root.'/packages/*/blocks'),
            ...self::globFiles($root.'/core/*/resources/views', 'blade.php'),
            ...self::globFiles($root.'/packages/*/resources/views', 'blade.php'),
            ...self::phpFiles($root.'/themes'),
            ...self::phpFiles($root.'/themes', 'blade.php'),
            ...self::phpFiles($root.'/studio'),
            ...self::phpFiles($root.'/studio', 'blade.php'),
            ...self::phpFiles($root.'/config'),
            ...self::phpFiles($root.'/bootstrap', recursive: false),
            ...self::phpFiles($root.'/bootstrapper/src'),
            ...self::phpFiles($root.'/tools/release'),
        ];

        foreach ($seedFiles as $seedFile) {
            $txt = (string) file_get_contents($seedFile);
            foreach (array_keys(self::extractRefs($txt, '', $classToFile, $nsClasses)) as $ref) {
                $seeds[$ref] = true;
            }
        }

        return [
            'classToFile' => $classToFile,
            'fileToClasses' => $fileToClasses,
            'fileText' => $fileText,
            'adjacency' => $adjacency,
            'seeds' => $seeds,
        ];
    }

    /**
     * @param  array<string, true>  $seeds
     * @param  array<string, array<string, true>>  $adjacency
     * @return array<string, true>
     */
    private static function traverse(array $seeds, array $adjacency): array
    {
        $visited = $seeds;
        $stack = array_keys($seeds);
        while ($stack !== []) {
            $current = array_pop($stack);
            foreach (array_keys($adjacency[$current] ?? []) as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $stack[] = $next;
                }
            }
        }

        return $visited;
    }

    /**
     * @param  array<string, string>  $classToFile
     * @param  array<string, array<string, string>>  $nsClasses
     * @return array<string, true>
     */
    private static function extractRefs(string $txt, string $ns, array $classToFile, array $nsClasses): array
    {
        $refs = [];
        $aliases = [];

        if (preg_match_all('/^\s*use\s+(?!function\s|const\s)([^;]+);/m', $txt, $useMatches) > 0) {
            foreach ($useMatches[1] as $rawUse) {
                $trimmed = trim($rawUse);
                if (preg_match('/^([A-Za-z0-9_\\\\]+)\\\\\{([^}]+)\}$/', $trimmed, $group) === 1) {
                    $prefix = ltrim($group[1], '\\');
                    foreach (explode(',', $group[2]) as $part) {
                        [$full, $alias] = self::parseImport($prefix.'\\'.trim($part));
                        $aliases[$alias] = $full;
                        if (isset($classToFile[$full])) {
                            $refs[$full] = true;
                        }
                    }

                    continue;
                }

                foreach (explode(',', $trimmed) as $part) {
                    [$full, $alias] = self::parseImport(trim($part));
                    $aliases[$alias] = $full;
                    if (isset($classToFile[$full])) {
                        $refs[$full] = true;
                    }
                }
            }
        }

        // Match both code FQNs and string class names (e.g. consumers/blocks arrays), handling double-escaped strings.
        $normalized = str_replace('\\\\', '\\', $txt);
        if (preg_match_all('/\\\\?(?:Flex|App)\\\\[A-Za-z0-9_\\\\]+/', $normalized, $fqnMatches) > 0) {
            foreach ($fqnMatches[0] as $match) {
                $candidate = ltrim($match, '\\');
                if (isset($classToFile[$candidate])) {
                    $refs[$candidate] = true;
                }
            }
        }

        if ($ns !== '' && isset($nsClasses[$ns]) && preg_match_all('/\b([A-Z][A-Za-z0-9_]*)\b/', $txt, $identMatches) > 0) {
            foreach ($identMatches[1] as $ident) {
                if (isset($nsClasses[$ns][$ident])) {
                    $refs[$nsClasses[$ns][$ident]] = true;
                }
            }
        }

        if ($ns !== '' && preg_match_all('/(?<![\\\\A-Za-z0-9_])([A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)+)/', $txt, $relMatches) > 0) {
            foreach ($relMatches[1] as $rel) {
                $candidate = $ns.'\\'.$rel;
                if (isset($classToFile[$candidate])) {
                    $refs[$candidate] = true;
                }
            }
        }

        foreach ($aliases as $alias => $base) {
            if (isset($classToFile[$base])) {
                continue;
            }
            if (preg_match_all('/\b'.preg_quote($alias, '/').'\\\\([A-Za-z0-9_\\\\]+)/', $txt, $subMatches) > 0) {
                foreach ($subMatches[1] as $suffix) {
                    $candidate = $base.'\\'.$suffix;
                    if (isset($classToFile[$candidate])) {
                        $refs[$candidate] = true;
                    }
                }
            }
        }

        return $refs;
    }

    /** @return array{string, string} */
    private static function parseImport(string $import): array
    {
        if (str_contains($import, ' as ')) {
            [$full, $alias] = explode(' as ', $import, 2);

            return [ltrim(trim($full), '\\'), trim($alias)];
        }

        $full = ltrim($import, '\\');
        $pos = strrpos($full, '\\');

        return [$full, $pos !== false ? substr($full, $pos + 1) : $full];
    }

    /** @return array<string, array<string, mixed>> */
    public static function packageManifests(string $root): array
    {
        $manifests = [];
        foreach (['core/*/composer.json', 'packages/*/composer.json'] as $pattern) {
            $files = glob($root.'/'.$pattern);
            if ($files === false) {
                continue;
            }
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $rel = str_replace('\\', '/', substr(dirname($file), strlen($root) + 1));
                $raw = file_get_contents($file);
                if ($raw === false) {
                    continue;
                }
                $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($data)) {
                    /** @var array<string, mixed> $data */
                    $manifests[$rel] = $data;
                }
            }
        }

        return $manifests;
    }

    private static function relPath(string $root, string $file): string
    {
        return str_replace('\\', '/', substr($file, strlen(rtrim($root, '/')) + 1));
    }

    private static function packageDir(string $root, string $file): string
    {
        $parts = explode('/', self::relPath($root, $file));

        return count($parts) >= 2 && in_array($parts[0], ['core', 'packages'], true)
            ? $parts[0].'/'.$parts[1]
            : $parts[0];
    }

    /** @return list<string> */
    private static function globFiles(string $pattern, string $extension = 'php'): array
    {
        $dirs = glob($pattern, GLOB_ONLYDIR);
        if ($dirs === false) {
            return [];
        }
        $files = [];
        foreach ($dirs as $dir) {
            array_push($files, ...self::phpFiles($dir, $extension));
        }

        return $files;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir, string $extension = 'php', bool $recursive = true): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $suffix = '.'.$extension;
        $files = [];

        $it = $recursive
            ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS))
            : new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);

        foreach ($it as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && str_ends_with($item->getFilename(), $suffix)) {
                $files[] = $item->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /** @param array<string, mixed> $data */
    private static function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function arrayField(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
