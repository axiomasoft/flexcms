<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

/** Publisher-side Stage 1 entrypoints and Stage 0 composition documents. */
final class ReleaseFiles
{
    /** Legacy W1 callers supply a verified T03 inventory. */
    public static function compose(array $files, TrustRoots $roots, string $pnpmLock): array
    {
        $root = dirname(__DIR__, 4);
        foreach (['packages/delivery/src', 'packages/sites/src/Installation', 'installer/src'] as $part) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$part")) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[substr($file->getPathname(), strlen($root) + 1)] = file_get_contents($file->getPathname());
                }
            }
        }
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'bootstrap/cache/') && $path !== 'bootstrap/cache/modules.php') {
                unset($files[$path]);
            }
        }

        return self::metadata($files, $roots, $pnpmLock, Json::decodeStrict($files['bootstrap/plan.json'])['modules']) + $files;
    }

    /** @param array<string, string> $files Migration and public resource bytes keyed by release path. */
    public static function metadata(array $files, TrustRoots $roots, string $pnpmLock, array $modules): array
    {
        $output['artisan'] = file_get_contents(__DIR__.'/artisan.php');
        $output['public/index.php'] = file_get_contents(__DIR__.'/index.php');
        $output['bootstrap/trust.json'] = Json::encode($roots->toArray());
        $output['bootstrap/registry.json'] = Json::encode($modules);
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
