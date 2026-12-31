<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class CoreAccessBoundaryArchTest extends TestCase
{
    public function test_core_contains_zero_forbidden_legacy_symbols(): void
    {
        $root = dirname(__DIR__, 2);
        $forbidden = ['AuthenticatedOperationContext', 'isAdminBypass', 'overrideAccess', 'MatrixPanel'];
        $violations = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/core', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            foreach ($forbidden as $symbol) {
                if (str_contains($content, $symbol)) {
                    $rel = substr($file->getPathname(), strlen($root) + 1);
                    $violations[] = "{$rel} contains forbidden symbol '{$symbol}'";
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function test_core_access_src_has_at_most_22_php_files_and_zero_aut_migrations(): void
    {
        $root = dirname(__DIR__, 2);
        $srcDir = $root.'/core/access/src';
        $phpFiles = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $phpFiles[] = $file->getPathname();
            }
        }

        self::assertLessThanOrEqual(22, count($phpFiles), 'core/access/src must contain at most 22 PHP files.');
        self::assertDirectoryDoesNotExist($root.'/core/access/database/migrations');
    }

    public function test_foundation_context_config_exists_and_disables_tenancy_for_single_and_multi_site(): void
    {
        $path = dirname(__DIR__, 2).'/config/corex-context.php';
        self::assertFileExists($path);
        /** @var array{profiles: array{single_site: array{tenancy_enabled: bool}, multi_site: array{tenancy_enabled: bool}, saas: array{tenancy_enabled: bool}}} $config */
        $config = require $path;

        self::assertFalse($config['profiles']['single_site']['tenancy_enabled']);
        self::assertFalse($config['profiles']['multi_site']['tenancy_enabled']);
        self::assertTrue($config['profiles']['saas']['tenancy_enabled']);
    }
}
