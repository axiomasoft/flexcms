<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class Psr4UniquenessArchTest extends TestCase
{
    public function test_all_monorepo_and_vendor_psr4_prefixes_are_unique_and_non_shadowing(): void
    {
        $root = dirname(__DIR__, 2);
        $entries = self::collectPsr4Entries($root);

        self::assertGreaterThan(50, count($entries), 'Expected monorepo and vendor PSR-4 prefixes to be scanned.');
        $violations = self::findCollisions($entries);
        self::assertSame([], $violations, 'PSR-4 prefix collisions or cross-package shadowing detected.');
    }

    public function test_detector_rejects_duplicate_and_shadowing_psr4_prefixes(): void
    {
        // Duplicate exact prefix across two packages (e.g. core/media vs packages/media).
        $dup = self::findCollisions([
            ['prefix' => 'FlexCMS\\Media\\', 'package' => 'flexcms/media-a', 'file' => 'a/composer.json'],
            ['prefix' => 'FlexCMS\\Media\\', 'package' => 'flexcms/media-b', 'file' => 'b/composer.json'],
        ]);
        self::assertNotEmpty($dup, 'Expected duplicate PSR-4 prefix to be rejected.');

        // Cross-package parent/child shadowing (e.g. FlexCMS\ shadowing FlexCMS\Site\).
        $shadow = self::findCollisions([
            ['prefix' => 'FlexCMS\\', 'package' => 'flexcms/foundation', 'file' => 'core/foundation/composer.json'],
            ['prefix' => 'FlexCMS\\Site\\', 'package' => 'flexcms/site', 'file' => 'packages/site/composer.json'],
        ]);
        self::assertNotEmpty($shadow, 'Expected parent/child PSR-4 prefix shadowing across distinct packages to be rejected.');

        // Parent/child sub-namespace within the SAME package (e.g. Blocks\ inside Forms\) is allowed.
        $samePkg = self::findCollisions([
            ['prefix' => 'FlexCMS\\Forms\\', 'package' => 'flexcms/forms', 'file' => 'packages/forms/composer.json'],
            ['prefix' => 'FlexCMS\\Forms\\Blocks\\', 'package' => 'flexcms/forms', 'file' => 'packages/forms/composer.json'],
        ]);
        self::assertSame([], $samePkg);
    }

    /**
     * @return list<array{prefix: string, package: string, file: string}>
     */
    private static function collectPsr4Entries(string $root): array
    {
        $patterns = [
            'composer.json',
            'bootstrapper/composer.json',
            'core/*/composer.json',
            'packages/*/composer.json',
            'products/chat/composer.json',
            'products/store/*/composer.json',
            'extra/vendors/*/packages/*/composer.json',
            'extra/vendors/tenant/php/*/composer.json',
        ];

        $entries = [];
        foreach ($patterns as $pattern) {
            $files = glob($root.'/'.$pattern);
            if ($files === false) {
                continue;
            }
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $raw = file_get_contents($file);
                if ($raw === false) {
                    continue;
                }
                $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    continue;
                }
                $pkg = is_string($decoded['name'] ?? null) ? $decoded['name'] : basename(dirname($file));
                $psr4 = $decoded['autoload']['psr-4'] ?? null;
                if (! is_array($psr4)) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
                foreach (array_keys($psr4) as $prefix) {
                    if (is_string($prefix) && $prefix !== '') {
                        $entries[] = [
                            'prefix' => $prefix,
                            'package' => $pkg,
                            'file' => $rel,
                        ];
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * @param  list<array{prefix: string, package: string, file: string}>  $entries
     * @return list<string>
     */
    private static function findCollisions(array $entries): array
    {
        $violations = [];
        $count = count($entries);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $entries[$i];
                $b = $entries[$j];
                if ($a['package'] === $b['package']) {
                    continue;
                }
                if ($a['prefix'] === $b['prefix']) {
                    $violations[] = "Duplicate PSR-4 prefix '{$a['prefix']}' in {$a['package']} ({$a['file']}) and {$b['package']} ({$b['file']})";
                } elseif (str_starts_with($a['prefix'], $b['prefix']) || str_starts_with($b['prefix'], $a['prefix'])) {
                    // Multi-package read-only upstream vendors share a root namespace within the same vendor directory
                    // (e.g. extra/vendors/packman/packages/{core,modules}). Composer resolves these via longest-prefix match.
                    $sameVendorDir = self::vendorFamily($a['file']) !== null
                        && self::vendorFamily($a['file']) === self::vendorFamily($b['file']);
                    if (! $sameVendorDir) {
                        $violations[] = "Shadowing PSR-4 prefix '{$a['prefix']}' ({$a['package']}) vs '{$b['prefix']}' ({$b['package']})";
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }

    private static function vendorFamily(string $relPath): ?string
    {
        if (str_starts_with($relPath, 'extra/vendors/')) {
            $parts = explode('/', $relPath);

            return $parts[2] ?? null;
        }

        return null;
    }
}
