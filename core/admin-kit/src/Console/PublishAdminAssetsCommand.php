<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Console;

use FlexCMS\AdminKit\Assets\AdminAsset;
use FlexCMS\AdminKit\Assets\AdminAssetRegistry;
use FlexCMS\AdminKit\Contracts\WithAdminAssets;
use FlexCMS\Foundation\Modules\Compiler\CompiledRegistryStore;
use Illuminate\Console\Command;
use ReflectionClass;
use Throwable;

/**
 * Publishes validated module JS/CSS assets with SHA-384 SRI hashes and writes
 * the manifest atomically to `bootstrap/cache/flex-admin-assets.php` (never `public/`).
 */
final class PublishAdminAssetsCommand extends Command
{
    protected $signature = 'flex:admin:publish-assets
        {--public-dir= : Override destination public assets directory (defaults to public/vendor/flex-admin)}
        {--manifest= : Override output manifest path (defaults to bootstrap/cache/flex-admin-assets.php)}
        {--grace=3600 : Grace period in seconds before old hash directories are garbage-collected}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Validates and publishes module admin JS/CSS assets with SRI integrity hashes.';

    public function handle(AdminAssetRegistry $registry): int
    {
        $rawPublic = $this->option('public-dir');
        $publicDir = is_string($rawPublic) && trim($rawPublic) !== ''
            ? rtrim(trim($rawPublic), '/\\')
            : $this->laravel->basePath('public/vendor/flex-admin');

        $rawManifest = $this->option('manifest');
        $manifestPath = is_string($rawManifest) && trim($rawManifest) !== ''
            ? trim($rawManifest)
            : $registry->manifestPath();

        $rawGrace = $this->option('grace');
        $grace = is_numeric($rawGrace) ? max(0, (int) $rawGrace) : 3600;

        $entries = $registry->registeredEntries();
        $entries = $this->mergeCompiledModuleAssets($entries);

        try {
            $manifest = $registry->publish(
                publicDir: $publicDir,
                manifestPath: $manifestPath,
                entries: $entries,
                gracePeriodSeconds: $grace,
            );
        } catch (Throwable $e) {
            if ($this->option('json') === true) {
                $this->output->writeln(json_encode([
                    'ok' => false,
                    'error' => $e->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }

        $summary = [
            'ok' => true,
            'manifest' => $manifestPath,
            'publicDir' => $publicDir,
            'published' => count($manifest),
            'assets' => array_keys($manifest),
        ];

        if ($this->option('json') === true) {
            $this->output->writeln(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf('Published %d admin asset(s) to %s (manifest: %s).', count($manifest), $publicDir, $manifestPath));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{asset: AdminAsset, packageRoot: string}>  $existing
     * @return list<array{asset: AdminAsset, packageRoot: string}>
     */
    private function mergeCompiledModuleAssets(array $existing): array
    {
        if (! $this->laravel->bound(CompiledRegistryStore::class)) {
            return $existing;
        }

        $store = $this->laravel->make(CompiledRegistryStore::class);
        if (! $store->exists()) {
            return $existing;
        }

        $compiled = $store->load();
        $allowedModules = [];
        foreach ($compiled->modules as $descriptor) {
            $allowedModules[$descriptor->name] = true;
        }

        $seen = [];
        $filtered = [];
        foreach ($existing as $entry) {
            $moduleId = $entry['asset']->moduleId;
            if (! isset($allowedModules[$moduleId])) {
                continue;
            }
            $key = $moduleId.':'.$entry['asset']->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $filtered[] = $entry;
        }

        foreach ($compiled->modules as $descriptor) {
            $providers = $descriptor->rawMetadata['panelProviders'] ?? null;
            if (! is_array($providers)) {
                continue;
            }
            foreach ($providers as $providerClass) {
                if (! is_string($providerClass) || ! class_exists($providerClass) || ! is_a($providerClass, WithAdminAssets::class, true)) {
                    continue;
                }
                $instance = $this->laravel->make($providerClass);
                if (! $instance instanceof WithAdminAssets) {
                    continue;
                }
                $packageRoot = $this->detectPackageRoot($providerClass);
                if ($packageRoot === null) {
                    continue;
                }
                foreach ($instance->adminAssets() as $asset) {
                    if (! isset($allowedModules[$asset->moduleId])) {
                        continue;
                    }
                    $key = $asset->moduleId.':'.$asset->id;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $filtered[] = [
                        'asset' => $asset,
                        'packageRoot' => $packageRoot,
                    ];
                }
            }
        }

        return $filtered;
    }

    /** @param class-string $className */
    private function detectPackageRoot(string $className): ?string
    {
        $file = (new ReflectionClass($className))->getFileName();
        if ($file === false) {
            return null;
        }
        $dir = dirname($file);
        for ($i = 0; $i < 6; $i++) {
            if (is_file($dir.'/composer.json')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return null;
    }
}
