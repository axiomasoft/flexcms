<?php

declare(strict_types=1);

namespace Tests\Arch;

use App\Composition\Compositions;
use App\Composition\Edition;
use FilesystemIterator;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Gate 2 (T-01):
 * - Every package in `core/*` and `packages/*` declares `extra.flexcms.kind` (`library|module`).
 * - Every module belongs to at least one typed composition in `App\Composition\Compositions`.
 * - `bootstrap/providers.php` matches `Compositions::providersForBootstrap()`.
 * - No `\Internal\` class in any shipped edition module is unreachable from providers, modules,
 *   commands, routes, migrations, configs, blocks, views, or public contracts.
 */
final class CompositionReachabilityArchTest extends TestCase
{
    public function test_every_package_declares_kind_and_every_module_belongs_to_a_composition(): void
    {
        $root = dirname(__DIR__, 2);
        $manifests = $this->packageManifests($root);
        self::assertCount(38, $manifests);

        $allCompositions = Compositions::all();
        $modulesInCompositions = [];
        foreach ($allCompositions as $composition) {
            foreach ($composition->modules as $moduleName) {
                $modulesInCompositions[$moduleName][] = $composition->name;
            }
        }

        $violations = [];

        foreach ($manifests as $relPath => $manifest) {
            $name = $this->stringField($manifest, 'name');
            $extra = $this->arrayField($manifest, 'extra');
            $flexcms = $this->arrayField($extra, 'flexcms');
            $laravel = $this->arrayField($extra, 'laravel');
            $kind = $flexcms['kind'] ?? null;
            $layer = $flexcms['layer'] ?? null;
            $providers = $this->stringList($laravel['providers'] ?? []);

            if (! in_array($kind, ['library', 'module'], true)) {
                $violations[] = "{$relPath}: extra.flexcms.kind must be 'library' or 'module'";

                continue;
            }

            if (! in_array($layer, ['foundation', 'platform', 'cms'], true)) {
                $violations[] = "{$relPath}: extra.flexcms.layer must be 'foundation', 'platform', or 'cms'";
            }

            if ($kind === 'library') {
                if ($providers !== []) {
                    $violations[] = "{$relPath}: library package must not declare extra.laravel.providers";
                }

                continue;
            }

            if ($providers === []) {
                $violations[] = "{$relPath}: module package must declare at least one provider in extra.laravel.providers";
            }

            foreach ($providers as $declaredProvider) {
                if (class_exists($declaredProvider) && ! is_a($declaredProvider, ServiceProvider::class, true)) {
                    $violations[] = "{$relPath}: declared provider {$declaredProvider} does not extend ServiceProvider";
                }
            }

            if (! isset($modulesInCompositions[$name])) {
                $violations[] = "{$relPath}: module {$name} belongs to no composition in App\\Composition\\Compositions";
            }

            foreach ($allCompositions as $candidateComposition) {
                if (! in_array($name, $candidateComposition->modules, true)) {
                    continue;
                }
                foreach ($providers as $requiredProvider) {
                    if (! in_array($requiredProvider, $candidateComposition->providers, true)) {
                        $violations[] = "{$relPath}: composition '{$candidateComposition->name}' lists module {$name} without provider {$requiredProvider}";
                    }
                }
            }
        }

        /** @var list<string> $bootstrapProviders */
        $bootstrapProviders = require $root.'/bootstrap/providers.php';
        self::assertSame(
            Compositions::providersForBootstrap(),
            $bootstrapProviders,
            'bootstrap/providers.php must match Compositions::providersForBootstrap().',
        );

        foreach (Edition::cases() as $edition) {
            $editionJsonPath = $root.'/editions/'.$edition->value.'/edition.json';
            $editionMeta = $this->readJson($editionJsonPath);
            $editionPackages = $this->stringList($editionMeta['packages'] ?? []);
            $knownPackages = [];
            foreach ($manifests as $manifest) {
                $pkgName = $this->stringField($manifest, 'name');
                if ($pkgName !== '') {
                    $knownPackages[$pkgName] = true;
                }
            }
            foreach ($editionPackages as $pkgName) {
                if (! isset($knownPackages[$pkgName])) {
                    $violations[] = "editions/{$edition->value}/edition.json: unknown package {$pkgName}";
                }
            }
        }

        self::assertSame([], $violations, "Composition violations:\n- ".implode("\n- ", $violations));
    }

    public function test_no_unreachable_internal_classes_exist_in_shipped_edition_modules(): void
    {
        $root = dirname(__DIR__, 2);
        $manifests = $this->packageManifests($root);

        $shippedDirs = [];
        foreach (Edition::cases() as $edition) {
            foreach (Compositions::forEdition($edition)->modules as $moduleName) {
                foreach ($manifests as $relPath => $manifest) {
                    if ($this->stringField($manifest, 'name') === $moduleName) {
                        $shippedDirs[$relPath] = true;
                    }
                }
            }
        }

        $srcFiles = [
            ...$this->phpFiles($root.'/app'),
            ...$this->globFiles($root.'/core/*/src'),
            ...$this->globFiles($root.'/packages/*/src'),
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
            $refs = $this->extractRefs($txt, $ns, $classToFile, $nsClasses);
            foreach ($fileToClasses[$file] ?? [] as $fqn) {
                $adjacency[$fqn] = $refs;
            }
        }

        /** @var array<string, true> $seeds */
        $seeds = [];
        foreach ($manifests as $manifest) {
            $extra = $this->arrayField($manifest, 'extra');
            foreach ($this->stringList($this->arrayField($extra, 'laravel')['providers'] ?? []) as $provider) {
                if (isset($classToFile[$provider])) {
                    $seeds[$provider] = true;
                }
            }
            $moduleClass = $this->arrayField($extra, 'packman')['module'] ?? null;
            if (is_string($moduleClass) && isset($classToFile[$moduleClass])) {
                $seeds[$moduleClass] = true;
            }
        }

        $seedFiles = [
            ...$this->globFiles($root.'/core/*/database/migrations'),
            ...$this->globFiles($root.'/packages/*/database/migrations'),
            ...$this->globFiles($root.'/core/*/routes'),
            ...$this->globFiles($root.'/packages/*/routes'),
            ...$this->globFiles($root.'/core/*/config'),
            ...$this->globFiles($root.'/packages/*/config'),
            ...$this->globFiles($root.'/core/*/blocks'),
            ...$this->globFiles($root.'/packages/*/blocks'),
            ...$this->globFiles($root.'/core/*/resources/views', 'blade.php'),
            ...$this->globFiles($root.'/packages/*/resources/views', 'blade.php'),
            ...$this->phpFiles($root.'/config'),
            ...$this->phpFiles($root.'/bootstrap', recursive: false),
            ...$this->phpFiles($root.'/bootstrapper/src'),
            ...$this->phpFiles($root.'/tools/release'),
        ];

        foreach ($seedFiles as $seedFile) {
            $txt = (string) file_get_contents($seedFile);
            foreach (array_keys($this->extractRefs($txt, '', $classToFile, $nsClasses)) as $ref) {
                $seeds[$ref] = true;
            }
        }

        foreach ($classToFile as $fqn => $file) {
            if (! str_contains($fqn, '\\Internal\\')) {
                $seeds[$fqn] = true;
            } elseif (preg_match('/\bimplements\s+/', $fileText[$file]) === 1) {
                $seeds[$fqn] = true;
            }
        }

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

        $unreached = [];
        foreach ($classToFile as $fqn => $file) {
            if (isset($visited[$fqn])) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
            $parts = explode('/', $rel);
            $pkgDir = count($parts) >= 2 ? $parts[0].'/'.$parts[1] : $parts[0];
            if (isset($shippedDirs[$pkgDir])) {
                $unreached[] = $fqn;
            }
        }
        sort($unreached, SORT_STRING);

        self::assertSame([], $unreached, "Unreachable Internal classes in shipped edition modules:\n- ".implode("\n- ", $unreached));
    }

    /**
     * @param  array<string, string>  $classToFile
     * @param  array<string, array<string, string>>  $nsClasses
     * @return array<string, true>
     */
    private function extractRefs(string $txt, string $ns, array $classToFile, array $nsClasses): array
    {
        $refs = [];
        $aliases = [];

        if (preg_match_all('/^\s*use\s+(?!function\s|const\s)([^;]+);/m', $txt, $useMatches) > 0) {
            foreach ($useMatches[1] as $rawUse) {
                $trimmed = trim($rawUse);
                if (preg_match('/^([A-Za-z0-9_\\\\]+)\\\\\{([^}]+)\}$/', $trimmed, $group) === 1) {
                    $prefix = ltrim($group[1], '\\');
                    foreach (explode(',', $group[2]) as $part) {
                        [$full, $alias] = $this->parseImport($prefix.'\\'.trim($part));
                        $aliases[$alias] = $full;
                        if (isset($classToFile[$full])) {
                            $refs[$full] = true;
                        }
                    }

                    continue;
                }

                foreach (explode(',', $trimmed) as $part) {
                    [$full, $alias] = $this->parseImport(trim($part));
                    $aliases[$alias] = $full;
                    if (isset($classToFile[$full])) {
                        $refs[$full] = true;
                    }
                }
            }
        }

        if (preg_match_all('/\\\\?(?:Flex|App)\\\\[A-Za-z0-9_\\\\]+/', $txt, $fqnMatches) > 0) {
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
    private function parseImport(string $import): array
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
    private function packageManifests(string $root): array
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
                $manifests[$rel] = $this->readJson($file);
            }
        }

        return $manifests;
    }

    /** @return list<string> */
    private function globFiles(string $pattern, string $extension = 'php'): array
    {
        $dirs = glob($pattern, GLOB_ONLYDIR);
        if ($dirs === false) {
            return [];
        }
        $files = [];
        foreach ($dirs as $dir) {
            array_push($files, ...$this->phpFiles($dir, $extension));
        }

        return $files;
    }

    /** @return list<string> */
    private function phpFiles(string $dir, string $extension = 'php', bool $recursive = true): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $suffix = '.'.$extension;
        $files = [];

        if ($recursive) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $item) {
                if ($item instanceof SplFileInfo && $item->isFile() && str_ends_with($item->getFilename(), $suffix)) {
                    $files[] = $item->getPathname();
                }
            }
        } else {
            $it = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);
            foreach ($it as $item) {
                if ($item instanceof SplFileInfo && $item->isFile() && str_ends_with($item->getFilename(), $suffix)) {
                    $files[] = $item->getPathname();
                }
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw, "Unreadable JSON: {$path}");
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function arrayField(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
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
