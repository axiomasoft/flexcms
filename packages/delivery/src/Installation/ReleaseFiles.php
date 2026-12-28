<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

/** Publisher-side Stage 1 entrypoints and Stage 0 composition documents. */
final class ReleaseFiles
{
    /**
     * Legacy W1 callers supply a verified T03 inventory.
     *
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public static function compose(array $files, TrustRoots $roots, string $pnpmLock): array
    {
        $root = dirname(__DIR__, 4);
        foreach (['packages/delivery/src', 'packages/sites/src/Installation', 'installer/src'] as $part) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$part")) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $contents = file_get_contents($file->getPathname());
                    if (is_string($contents)) {
                        $files[substr($file->getPathname(), strlen($root) + 1)] = $contents;
                    }
                }
            }
        }
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'bootstrap/cache/') && $path !== 'bootstrap/cache/modules.php') {
                unset($files[$path]);
            }
        }
        $planData = Json::decodeStrict($files['bootstrap/plan.json']);
        /** @var array<string, string> $modules */
        $modules = is_array($planData) && is_array($planData['modules'] ?? null) ? $planData['modules'] : [];

        return self::metadata($files, $roots, $pnpmLock, $modules) + $files;
    }

    /**
     * @param  array<string, string>  $files  Migration and public resource bytes keyed by release path.
     * @param  array<string, mixed>  $modules
     * @return array<string, string>
     */
    public static function metadata(array $files, TrustRoots $roots, string $pnpmLock, array $modules): array
    {
        $output = [
            'artisan' => (string) file_get_contents(__DIR__.'/artisan.php'),
            'public/index.php' => (string) file_get_contents(__DIR__.'/index.php'),
            'bootstrap/trust.json' => Json::encode($roots->toArray()),
            'bootstrap/registry.json' => Json::encode($modules),
        ];
        $migrations = [];
        $assets = [];
        foreach ($files as $path => $bytes) {
            if (str_contains($path, '/database/migrations/') && str_ends_with($path, '.php')) {
                $migrations[$path] = hash('sha256', $bytes);
                if (str_starts_with($path, 'packages/delivery/')) {
                    $migrations[$target = 'database/migrations/'.basename($path)] = $migrations[$path];
                    $output[$target] = $bytes;
                }
            }
            if (str_starts_with($path, 'public/') && (str_ends_with($path, '.css') || str_starts_with($path, 'public/assets/'))) {
                $assets[$path] = hash('sha256', $bytes);
            }
        }
        $output['bootstrap/schema-plan.json'] = Json::encode(['migrations' => $migrations]);
        $output['public/build/manifest.json'] = Json::encode($assets);
        $output['pnpm-lock.yaml'] = $pnpmLock;

        return $output;
    }
}
