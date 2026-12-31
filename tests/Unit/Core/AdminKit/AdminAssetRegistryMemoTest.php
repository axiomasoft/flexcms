<?php

declare(strict_types=1);

namespace Tests\Unit\Core\AdminKit;

use Flex\AdminKit\Assets\AdminAsset;
use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Kernel\Support\AtomicFile;
use Flex\Seo\SeoModule;
use PHPUnit\Framework\TestCase;

final class AdminAssetRegistryMemoTest extends TestCase
{
    public function test_compiled_module_ids_and_manifest_are_memoized_and_manifest_reloads_on_mtime_change(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcms-asset-memo-'.bin2hex(random_bytes(5));
        mkdir($tmpDir, 0700, true);

        try {
            $storePath = $tmpDir.'/flex-modules.php';
            $manifestPath = $tmpDir.'/flex-admin-assets.php';

            $store = new CompiledRegistryStore($storePath);
            $store->write(new CompiledModules(
                schemaVersion: CompiledModules::SCHEMA_VERSION,
                stateEpoch: 1,
                containsClosures: false,
                discoveryOrder: DiscoverySource::orderedValues(),
                modules: [
                    new ModuleDescriptor(
                        name: 'flexcms/seo',
                        class: SeoModule::class,
                        source: DiscoverySource::Official,
                        version: '2.0.0',
                        tablePrefix: 'seo',
                    ),
                ],
                routeTable: [],
                permissionTable: [],
                blockTable: [],
                slotTable: [],
                operationTable: [],
                facetIndex: [],
                extenderBindings: [],
            ));

            $manifestV1 = [
                'seo:styles' => [
                    'moduleId' => 'flexcms/seo',
                    'id' => 'styles',
                    'type' => 'style',
                    'href' => '/assets/v1.css',
                    'integrity' => 'sha384-v1',
                    'panelIds' => ['admin'],
                    'cspNonce' => true,
                    'priority' => 10,
                    'hashDir' => 'v1',
                ],
            ];
            file_put_contents($manifestPath, '<?php return '.var_export($manifestV1, true).';');
            touch($manifestPath, 1_700_000_000);

            $registry = new AdminAssetRegistry($manifestPath);

            // First resolve reads compiled store from disk.
            $moduleIds = $registry->resolveCompiledModuleIds($store);
            self::assertSame(['flexcms/seo'], $moduleIds);

            // Delete compiled store file: memoized value MUST still be returned without re-reading disk.
            unlink($storePath);
            self::assertSame(['flexcms/seo'], $registry->resolveCompiledModuleIds($store));

            // Panel assets load manifest v1 and memoize.
            $assetsV1 = $registry->assetsForPanel('admin', $moduleIds);
            self::assertCount(1, $assetsV1);
            self::assertSame('/assets/v1.css', $assetsV1[0]['href']);

            // Rewrite manifest with newer mtime: cache invalidates automatically.
            $manifestV2 = $manifestV1;
            $manifestV2['seo:styles']['href'] = '/assets/v2.css';
            file_put_contents($manifestPath, '<?php return '.var_export($manifestV2, true).';');
            touch($manifestPath, 1_700_000_010);

            $assetsV2 = $registry->assetsForPanel('admin', $moduleIds);
            self::assertSame('/assets/v2.css', $assetsV2[0]['href']);

            $registry->resetCompiledModulesCache();
            self::assertNull($registry->resolveCompiledModuleIds($store));
        } finally {
            @unlink($tmpDir.'/flex-modules.php');
            @unlink($tmpDir.'/flex-admin-assets.php');
            @rmdir($tmpDir);
        }
    }

    public function test_publish_updates_memoized_manifest_and_clears_panel_cache_within_same_second(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcms-asset-pub-'.bin2hex(random_bytes(5));
        $pkgDir = $tmpDir.'/pkg';
        $publicDir = $tmpDir.'/public';
        $manifestPath = $tmpDir.'/flex-admin-assets.php';
        mkdir($pkgDir.'/assets', 0700, true);
        mkdir($publicDir, 0700, true);

        try {
            $cssFile = $pkgDir.'/assets/app.css';
            file_put_contents($cssFile, '@layer flex { .a { color: red; } }');

            $registry = new AdminAssetRegistry($manifestPath);
            $registry->register(
                new AdminAsset(
                    moduleId: 'flexcms/test',
                    id: 'styles',
                    type: AdminAsset::TYPE_STYLE,
                    source: 'assets/app.css',
                    panelIds: ['admin'],
                ),
                $pkgDir,
            );

            $registry->publish($publicDir, $manifestPath, nowTimestamp: 1_700_000_000);
            $assetsV1 = $registry->assetsForPanel('admin', ['flexcms/test']);
            self::assertCount(1, $assetsV1);

            $mtimeBefore = filemtime($manifestPath);
            file_put_contents($cssFile, '@layer flex { .a { color: blue; } }');
            $registry->publish($publicDir, $manifestPath, nowTimestamp: 1_700_000_000);
            if ($mtimeBefore !== false) {
                touch($manifestPath, $mtimeBefore);
            }

            $assetsV2 = $registry->assetsForPanel('admin', ['flexcms/test']);
            self::assertCount(1, $assetsV2);
            self::assertNotSame($assetsV1[0]['href'], $assetsV2[0]['href']);
            self::assertNotSame($assetsV1[0]['integrity'], $assetsV2[0]['integrity']);
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    public function test_separate_registry_instance_detects_same_second_atomic_manifest_replacement(): void
    {
        $tmpDir = sys_get_temp_dir().'/flexcms-asset-stat-'.bin2hex(random_bytes(5));
        $manifestPath = $tmpDir.'/flex-admin-assets.php';
        mkdir($tmpDir, 0700, true);

        try {
            $v1 = [
                'flexcms/seo:styles' => [
                    'moduleId' => 'flexcms/seo',
                    'id' => 'styles',
                    'type' => 'style',
                    'href' => '/vendor/flex-admin/seo/aaa/app.css',
                    'integrity' => 'sha384-v1',
                    'panelIds' => ['admin'],
                    'cspNonce' => true,
                    'priority' => 10,
                    'hashDir' => 'seo/aaa',
                ],
            ];
            AtomicFile::writePhpReturn($manifestPath, $v1);
            $fixedMtime = 1_700_000_050;
            touch($manifestPath, $fixedMtime);

            $reader = new AdminAssetRegistry($manifestPath);
            $first = $reader->assetsForPanel('admin', ['flexcms/seo']);
            self::assertSame('/vendor/flex-admin/seo/aaa/app.css', $first[0]['href']);

            // Separate publisher atomically replaces the manifest with the exact same mtime.
            $v2 = $v1;
            $v2['flexcms/seo:styles']['href'] = '/vendor/flex-admin/seo/bbb/app.css';
            $v2['flexcms/seo:styles']['integrity'] = 'sha384-v2';
            AtomicFile::writePhpReturn($manifestPath, $v2);
            touch($manifestPath, $fixedMtime);

            // Reader detects inode change via ino:mtime:size signature.
            $second = $reader->assetsForPanel('admin', ['flexcms/seo']);
            self::assertSame('/vendor/flex-admin/seo/bbb/app.css', $second[0]['href']);
            self::assertSame('sha384-v2', $second[0]['integrity']);
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
        }
        @rmdir($dir);
    }
}
