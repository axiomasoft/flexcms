<?php

declare(strict_types=1);

namespace Tests\Unit\Core\AdminKit;

use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Enums\DiscoverySource;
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
}
