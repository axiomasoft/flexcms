<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class ZeroLegacyDirectoriesTest extends TestCase
{
    /** @var list<string> */
    private const array LEGACY_DIRECTORIES = [
        'extra/corex',
        'extra/vendors/commerz',
        'tools/schema',
        'installer',
        'profiles',
        'packages/delivery',
        'packages/sites',
        'packages/media-publication',
        'packages/studio-pickup',
        'packages/storefront',
        'packages/migrate',
        'core/chat',
        'core/search-meilisearch',
        'products/chat',
        'products/store',
        'editions/store',
        'editions/store-enterprise',
        'app/Bridge',
        'app/Publication',
        'app/Compat/LegacySites',
    ];

    /** @var list<string> */
    private const array EXPECTED_VENDORS = [
        'azguard',
        'chatom',
        'packman',
        'tenant',
        'themeply',
        'vaulter',
    ];

    /** @var list<string> */
    private const array EXPECTED_EDITIONS = [
        'agency',
        'cms',
        'platform-core',
    ];

    public function test_all_legacy_and_extracted_directories_are_removed(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertCount(20, self::LEGACY_DIRECTORIES);
        self::assertSame([], self::findLeftovers($root));
    }

    public function test_expected_monorepo_topology_exists(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertSame(self::EXPECTED_VENDORS, self::listSubdirs($root.'/extra/vendors'));
        self::assertCount(28, self::listSubdirs($root.'/core'));
        self::assertCount(10, self::listSubdirs($root.'/packages'));
        self::assertDirectoryExists($root.'/packages/chat');
        self::assertDirectoryExists($root.'/packages/bundle');
        self::assertDirectoryExists($root.'/packages/seo');
        self::assertDirectoryDoesNotExist($root.'/products');
        self::assertDirectoryExists($root.'/bootstrapper/src');
        self::assertSame(self::EXPECTED_EDITIONS, self::listSubdirs($root.'/editions'));
    }

    public function test_detector_flags_leftover_legacy_directory(): void
    {
        $tmp = sys_get_temp_dir().'/flexcms-legacy-check-'.bin2hex(random_bytes(5));
        mkdir($tmp.'/packages/studio-pickup', 0755, true);
        try {
            self::assertSame(['packages/studio-pickup'], self::findLeftovers($tmp));
        } finally {
            rmdir($tmp.'/packages/studio-pickup');
            rmdir($tmp.'/packages');
            rmdir($tmp);
        }
    }

    /** @return list<string> */
    private static function findLeftovers(string $root): array
    {
        $leftovers = [];
        foreach (self::LEGACY_DIRECTORIES as $rel) {
            if (is_dir($root.'/'.$rel)) {
                $leftovers[] = $rel;
            }
        }

        return $leftovers;
    }

    /** @return list<string> */
    private static function listSubdirs(string $dir): array
    {
        $entries = glob($dir.'/*', GLOB_ONLYDIR);
        if ($entries === false) {
            return [];
        }
        $names = array_map('basename', $entries);
        sort($names, SORT_STRING);

        return $names;
    }
}
