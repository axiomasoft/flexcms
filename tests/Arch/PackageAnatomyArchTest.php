<?php

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Support\ServiceProvider;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Enforces the canonical FlexCMS package anatomy across all `packages/*` and `products/*` modules:
 * - Every package declares `extra.packman.module` pointing to a valid `ModuleDefinition` subclass.
 * - Every package declares `extra.laravel.providers` pointing to valid `ServiceProvider` subclasses.
 * - Zero Blade templates live inside `src/` (must live under `resources/views/` or `blocks/`).
 * - Zero legacy root `views/` directories exist outside `resources/views/`.
 * - Zero stray `tests/` directories exist inside `packages/*` (tests are centralized under `tests/`).
 */
final class PackageAnatomyArchTest extends TestCase
{
    public function test_all_packages_and_products_follow_standard_anatomy(): void
    {
        $root = dirname(__DIR__, 2);
        $packageDirs = $this->discoverPackageDirectories($root);
        self::assertGreaterThanOrEqual(19, count($packageDirs), 'Expected at least 12 CMS packages + 7 product packages.');

        $violations = [];

        foreach ($packageDirs as $dir) {
            $rel = str_replace('\\', '/', substr($dir, strlen($root) + 1));
            $composerPath = $dir.'/composer.json';
            if (! is_file($composerPath)) {
                $violations[] = "{$rel}: missing composer.json";

                continue;
            }

            $decoded = json_decode((string) file_get_contents($composerPath), true);
            if (! is_array($decoded)) {
                $violations[] = "{$rel}: invalid composer.json";

                continue;
            }

            $moduleClass = $decoded['extra']['packman']['module'] ?? null;
            if (! is_string($moduleClass) || $moduleClass === '' || ! is_a($moduleClass, ModuleDefinition::class, true)) {
                $violations[] = "{$rel}: extra.packman.module must reference a valid ModuleDefinition subclass";
            }

            $providers = $decoded['extra']['laravel']['providers'] ?? null;
            if (! is_array($providers) || $providers === []) {
                $violations[] = "{$rel}: extra.laravel.providers must declare at least one ServiceProvider";
            } else {
                foreach ($providers as $provider) {
                    if (! is_string($provider) || ! is_a($provider, ServiceProvider::class, true)) {
                        $violations[] = "{$rel}: invalid provider entry in extra.laravel.providers";
                    }
                }
            }

            if (is_dir($dir.'/views')) {
                $violations[] = "{$rel}/views: Blade views must live under resources/views/, not views/";
            }

            if (str_starts_with($rel, 'packages/') && is_dir($dir.'/tests')) {
                $violations[] = "{$rel}/tests: package tests must live under root tests/";
            }

            $srcDir = $dir.'/src';
            if (is_dir($srcDir)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file instanceof \SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                        $fileRel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                        $violations[] = "{$fileRel}: Blade templates must live under resources/views/, never under src/";
                    }
                }
            }
        }

        self::assertSame([], $violations, 'Package anatomy violations detected.');
    }

    /** @return list<string> */
    private function discoverPackageDirectories(string $root): array
    {
        $dirs = [];
        foreach (['packages/*', 'products/chat', 'products/store/*'] as $pattern) {
            $found = glob($root.'/'.$pattern, GLOB_ONLYDIR);
            if ($found !== false) {
                array_push($dirs, ...$found);
            }
        }
        sort($dirs, SORT_STRING);

        return $dirs;
    }
}
