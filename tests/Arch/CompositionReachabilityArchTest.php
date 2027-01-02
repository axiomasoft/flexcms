<?php

declare(strict_types=1);

namespace Tests\Arch;

use App\Composition\Compositions;
use App\Composition\Edition;
use FlexQa\Architecture\ReachabilityGraph;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2).'/tools/qa/architecture/ReachabilityGraph.php';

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

        $unreached = ReachabilityGraph::unreachableInternal($root, packageFilter: array_keys($shippedDirs));

        self::assertSame([], $unreached, "Unreachable Internal classes in shipped edition modules:\n- ".implode("\n- ", $unreached));
    }

    /** @return array<string, array<string, mixed>> */
    private function packageManifests(string $root): array
    {
        return ReachabilityGraph::packageManifests($root);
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
