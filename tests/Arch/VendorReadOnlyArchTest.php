<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class VendorReadOnlyArchTest extends TestCase
{
    /** @var list<string> */
    private const array EXPECTED_VENDORS = [
        'azguard',
        'chatom',
        'packman',
        'tenant',
        'themeply',
        'vaulter',
    ];

    public function test_all_six_vendors_match_manifest_sha256_and_packman_plugins_exists(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertDirectoryDoesNotExist($root.'/extra/corex');
        $vendorDirs = glob($root.'/extra/vendors/*', GLOB_ONLYDIR);
        self::assertIsArray($vendorDirs);
        $vendorNames = array_map(basename(...), $vendorDirs);
        sort($vendorNames, SORT_STRING);
        self::assertSame(self::EXPECTED_VENDORS, $vendorNames);
        self::assertFileExists($root.'/extra/vendors/packman/packages/plugins/composer.json');

        $manifestPath = $root.'/extra/manifest.json';
        self::assertFileExists($manifestPath);
        /** @var array{vendors: array<string, mixed>} $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $actualVendors = array_keys($manifest['vendors']);
        sort($actualVendors, SORT_STRING);
        self::assertSame(self::EXPECTED_VENDORS, $actualVendors);

        [$exitCode, , $stderr] = self::runVerifier($root, ['--verify']);
        self::assertSame(0, $exitCode, "Vendor SHA-256 verification failed: {$stderr}");
    }

    public function test_detects_single_byte_tampering_in_vendor_manifest_and_file(): void
    {
        $root = dirname(__DIR__, 2);
        $manifestPath = $root.'/extra/manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        // 1. Flip 1 hex character in a vendor digest in a temp copy of manifest.json.
        $tampered = $manifest;
        $origDigest = $tampered['vendors']['packman']['digests']['axiomasoft/packman-plugins'];
        self::assertIsString($origDigest);
        $flipped = ($origDigest[0] === '0' ? '1' : '0').substr($origDigest, 1);
        $tampered['vendors']['packman']['digests']['axiomasoft/packman-plugins'] = $flipped;

        $tmpManifest = tempnam(sys_get_temp_dir(), 'vendor-manifest-');
        self::assertIsString($tmpManifest);
        file_put_contents($tmpManifest, json_encode($tampered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        try {
            [$exitCode, , $stderr] = self::runVerifier($root, ['--verify', '--manifest='.$tmpManifest]);
            self::assertNotSame(0, $exitCode, 'Tampered vendor digest must fail verification.');
            self::assertStringContainsString('Digest mismatch', $stderr);
        } finally {
            if (is_file($tmpManifest)) {
                unlink($tmpManifest);
            }
        }

        // 2. Mutate 1 byte of a copied vendor file in an isolated temp root.
        $tmpRoot = sys_get_temp_dir().'/flexcms-vendor-tamper-'.getmypid().'-'.bin2hex(random_bytes(4));
        $tmpPluginDir = $tmpRoot.'/extra/vendors/packman/packages/plugins';
        mkdir($tmpPluginDir, 0755, true);
        self::copyDir($root.'/extra/vendors/packman/packages/plugins', $tmpPluginDir);
        $composerFile = $tmpPluginDir.'/composer.json';
        $origComposer = file_get_contents($composerFile);
        self::assertIsString($origComposer);
        file_put_contents($composerFile, $origComposer.' ');

        $miniManifest = [
            'vendors' => $manifest['vendors'],
        ];
        file_put_contents($tmpRoot.'/extra/manifest.json', json_encode($miniManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        try {
            [$exitCode, , $stderr] = self::runVerifier($root, ['--verify', '--root='.$tmpRoot]);
            self::assertNotSame(0, $exitCode, 'Single-byte modification in vendor file must fail verification.');
            self::assertStringContainsString('Digest mismatch for axiomasoft/packman-plugins', $stderr);
        } finally {
            self::removeDir($tmpRoot);
        }
    }

    /**
     * @param  list<string>  $args
     * @return array{int, string, string}
     */
    private static function runVerifier(string $root, array $args): array
    {
        $cmd = array_merge([PHP_BINARY, $root.'/scripts/sync-vendors.php'], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [$exitCode, $stdout, $stderr];
    }

    private static function copyDir(string $src, string $dst): void
    {
        if (! is_dir($dst)) {
            mkdir($dst, 0755, true);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst.'/'.$rel;
            if ($item->isDir()) {
                if (! is_dir($target)) {
                    mkdir($target, 0755, true);
                }
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
