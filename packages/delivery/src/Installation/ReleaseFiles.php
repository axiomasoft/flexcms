<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use FlexCMS\Delivery\Trust\CanonicalJson as Json;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

/** Publisher-side overlay for a verified T03 archive. No Composer changes on the host. */
final class ReleaseFiles
{
    public static function compose(array $files, TrustRoots $roots, string $pnpmLock): array
    {
        $root = dirname(__DIR__, 4);
        foreach (['packages/delivery/src', 'packages/sites/src/Installation', 'installer/src'] as $part) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$part")) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[substr($file->getPathname(), strlen($root)+1)] = file_get_contents($file->getPathname());
                }
            }
        }
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, 'bootstrap/cache/') && $path !== 'bootstrap/cache/modules.php') {
                unset($files[$path]);
            }
        }
        $files['artisan'] = file_get_contents(__DIR__.'/artisan.php');
        $files['public/index.php'] = file_get_contents(__DIR__.'/index.php');
        $files['bootstrap/trust.json'] = Json::encode($roots->toArray());
        $files['bootstrap/registry.json'] = Json::encode(Json::decodeStrict($files['bootstrap/plan.json'])['modules']);
        $migrations = [];
        $assets = [];
        foreach ($files as $path => $bytes) {
            if (str_contains($path, '/database/migrations/') && str_ends_with($path, '.php')) {
                $migrations[$path] = hash('sha256', $bytes);
                if (str_starts_with($path, 'packages/delivery/')) {
                    $migrations[$target = 'database/migrations/'.basename($path)] = $migrations[$path];
                    $files[$target] = $bytes;
                }
            }
            if (str_starts_with($path, 'public/') && str_ends_with($path, '.css')) {
                $assets[$path] = hash('sha256', $bytes);
            }
        }
        $files['bootstrap/schema-plan.json'] = Json::encode(['migrations' => $migrations]);
        $files['public/build/manifest.json'] = Json::encode($assets);
        $files["pnpm-lock.yaml"] = $pnpmLock;
        return $files;
    }
}
