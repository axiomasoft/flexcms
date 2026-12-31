<?php

declare(strict_types=1);

namespace Flex\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Pure-PHP deterministic offline Composer dist repository builder.
 *
 * Packs all `core/*` packages and the 5 read-only base PHP vendors in
 * `extra/vendors/{packman,azguard,vaulter,tenant,chatom}` into content-addressed
 * ZIP archives with fixed DOS mtimes and Unix permissions. Never packs `examples/*`,
 * never follows symlinks, and never modifies `extra/vendors/*`.
 */
final class EditionDistBuilder
{
    public const int FIXED_MTIME = 315532800; // 1980-01-01 00:00:00 UTC

    /** @var list<string> */
    private const array PHP_VENDORS = [
        'packman',
        'azguard',
        'vaulter',
        'tenant',
        'chatom',
    ];

    /** @var list<string> */
    private const array PROPRIETARY_PLATFORM_PACKAGES = [
        'flexcms/bootstrapper',
        'flexcms/extensions',
        'flexcms/identity',
        'flexcms/setup',
        'flexcms/system',
        'flexcms/trust',
    ];

    /**
     * @return array{
     *     packages: array<string, array<string, array<string, mixed>>>,
     *     origins: array<string, array<string, mixed>>,
     *     repositorySha256: string,
     *     packageCount: int
     * }
     */
    public static function build(string $repoRoot, string $distDir): array
    {
        $repoRoot = rtrim($repoRoot, '/');
        $distDir = rtrim($distDir, '/');
        if (! is_dir($distDir) && ! mkdir($distDir, 0755, true) && ! is_dir($distDir)) {
            throw new RuntimeException("Unable to create dist directory: {$distDir}");
        }

        $manifestRaw = file_get_contents($repoRoot.'/extra/manifest.json');
        if ($manifestRaw === false) {
            throw new RuntimeException('Unreadable extra/manifest.json');
        }
        $manifest = json_decode($manifestRaw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest)) {
            throw new RuntimeException('Invalid extra/manifest.json');
        }

        $sources = is_array($manifest['sources'] ?? null) ? $manifest['sources'] : [];
        $platform = is_array($sources['platform'] ?? null) ? $sources['platform'] : [];
        $platformUrl = self::requireString($platform['url'] ?? null, 'sources.platform.url');
        $platformCommit = self::requireString($platform['commit'] ?? null, 'sources.platform.commit');

        /** @var array<string, array<string, array<string, mixed>>> $packages */
        $packages = [];
        /** @var array<string, array<string, mixed>> $origins */
        $origins = [];

        // 1. All 17 Tier-1 packages under core/*
        $coreDirs = glob($repoRoot.'/core/*', GLOB_ONLYDIR);
        if ($coreDirs === false) {
            throw new RuntimeException('Unable to list core/* directories');
        }
        sort($coreDirs, SORT_STRING);
        foreach ($coreDirs as $pkgDir) {
            $dirName = basename($pkgDir);
            if ($dirName === 'chat') {
                throw new RuntimeException('Legacy core/chat directory must not exist.');
            }
            $meta = self::readPackageComposer($pkgDir);
            $name = self::requireString($meta['name'] ?? null, "core/{$dirName} name");
            self::packDir(
                pkgDir: $pkgDir,
                distDir: $distDir,
                canonicalName: $name,
                version: '2.0.0',
                originUrl: $platformUrl,
                originCommit: $platformCommit,
                relPath: "core/{$dirName}",
                composerJson: $meta,
                packages: $packages,
                origins: $origins,
            );
        }

        // 2. All 5 read-only base PHP vendors under extra/vendors/*
        $vendors = is_array($manifest['vendors'] ?? null) ? $manifest['vendors'] : [];
        foreach (self::PHP_VENDORS as $vendorKey) {
            $spec = is_array($vendors[$vendorKey] ?? null) ? $vendors[$vendorKey] : null;
            if ($spec === null) {
                throw new RuntimeException("Missing vendor '{$vendorKey}' in extra/manifest.json");
            }
            $vUrl = self::requireString($spec['url'] ?? null, "vendors.{$vendorKey}.url");
            $vCommit = self::requireString($spec['commit'] ?? null, "vendors.{$vendorKey}.commit");
            $vVersion = self::requireString($spec['version'] ?? null, "vendors.{$vendorKey}.version");
            $vSubdir = self::requireString($spec['subdir'] ?? null, "vendors.{$vendorKey}.subdir");
            $vPackages = is_array($spec['packages'] ?? null) ? $spec['packages'] : [];
            ksort($vPackages, SORT_STRING);

            foreach ($vPackages as $dirName => $canonicalName) {
                $pkgName = self::requireString($canonicalName, "vendors.{$vendorKey}.packages.{$dirName}");
                $relPath = "extra/vendors/{$vendorKey}/{$vSubdir}/{$dirName}";
                $pkgDir = $repoRoot.'/'.$relPath;
                if (! is_dir($pkgDir)) {
                    throw new RuntimeException("Missing vendor package directory: {$relPath}");
                }
                $meta = self::readPackageComposer($pkgDir);
                self::packDir(
                    pkgDir: $pkgDir,
                    distDir: $distDir,
                    canonicalName: $pkgName,
                    version: $vVersion,
                    originUrl: $vUrl,
                    originCommit: $vCommit,
                    relPath: $relPath,
                    composerJson: $meta,
                    packages: $packages,
                    origins: $origins,
                );
            }
        }

        ksort($packages, SORT_STRING);
        ksort($origins, SORT_STRING);

        $originsBytes = json_encode($origins, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $packagesBytes = json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        self::publishImmutable($distDir.'/origins.json', $originsBytes);
        self::publishImmutable($distDir.'/packages.json', $packagesBytes);

        return [
            'packages' => $packages,
            'origins' => $origins,
            'repositorySha256' => hash('sha256', $packagesBytes),
            'packageCount' => count($packages),
        ];
    }

    /**
     * @param  array<string, mixed>  $composerJson
     * @param  array<string, array<string, array<string, mixed>>>  $packages
     * @param  array<string, array<string, mixed>>  $origins
     */
    private static function packDir(
        string $pkgDir,
        string $distDir,
        string $canonicalName,
        string $version,
        string $originUrl,
        string $originCommit,
        string $relPath,
        array $composerJson,
        array &$packages,
        array &$origins,
    ): void {
        if (isset($origins[$canonicalName])) {
            throw new RuntimeException("Duplicate package in dist: {$canonicalName}");
        }
        if (preg_match('~^(?:packman|azguard|vaulter|tenant|chatom|corex)/~', $canonicalName) === 1
            || str_starts_with($canonicalName, 'axioma-studio/')) {
            throw new RuntimeException("Forbidden legacy vendor prefix: {$canonicalName}");
        }
        if (str_starts_with($canonicalName, 'axiomasoft/')) {
            $short = substr($canonicalName, strlen('axiomasoft/'));
            $allowed = false;
            foreach (self::PHP_VENDORS as $vendor) {
                if ($short === $vendor || str_starts_with($short, $vendor.'-')) {
                    $allowed = true;
                    break;
                }
            }
            if (! $allowed) {
                throw new RuntimeException("Unlisted vendor package: {$canonicalName}");
            }
        } elseif (! str_starts_with($canonicalName, 'flexcms/')) {
            throw new RuntimeException("External package forbidden in dist: {$canonicalName}");
        }
        if (str_starts_with($relPath, 'examples/')) {
            throw new RuntimeException("Refusing to pack examples/: {$relPath}");
        }
        $declaredName = self::requireString($composerJson['name'] ?? null, "{$relPath} name");
        $license = self::requireString($composerJson['license'] ?? null, "{$relPath} license");
        $licenseAllowed = $license === 'MIT'
            || ($license === 'proprietary' && in_array($canonicalName, self::PROPRIETARY_PLATFORM_PACKAGES, true));
        if ($declaredName !== $canonicalName || ! $licenseAllowed) {
            throw new RuntimeException("Invalid manifest for {$canonicalName}: name={$declaredName}, license={$license}");
        }

        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pkgDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isLink()) {
                throw new RuntimeException("Refusing symlink in {$item->getPathname()}");
            }
            if (! $item->isFile()) {
                continue;
            }
            $relFile = str_replace('\\', '/', substr($item->getPathname(), strlen($pkgDir) + 1));
            $files[$relFile] = $item->getPathname();
        }
        ksort($files, SORT_STRING);

        $tmpZip = tempnam(sys_get_temp_dir(), 'flexcms-dist-');
        if ($tmpZip === false) {
            throw new RuntimeException("Unable to create temp zip for {$canonicalName}");
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpZip, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException("Unable to open temp zip for {$canonicalName}");
            }
            foreach ($files as $relFile => $absPath) {
                $entryName = 'package/'.$relFile;
                $bytes = file_get_contents($absPath);
                if ($bytes === false) {
                    $zip->close();
                    throw new RuntimeException("Unreadable file: {$absPath}");
                }
                if (! $zip->addFromString($entryName, $bytes)) {
                    $zip->close();
                    throw new RuntimeException("Failed to add {$entryName} to zip");
                }
                $zip->setMtimeName($entryName, self::FIXED_MTIME);
                $mode = str_starts_with($relFile, 'bin/') ? 0100755 : 0100644;
                $zip->setExternalAttributesName($entryName, ZipArchive::OPSYS_UNIX, $mode << 16);
                $zip->setCompressionName($entryName, ZipArchive::CM_DEFLATE);
            }
            $zip->close();

            $zipBytes = file_get_contents($tmpZip);
            if ($zipBytes === false) {
                throw new RuntimeException("Unable to read built zip for {$canonicalName}");
            }
        } finally {
            if (is_file($tmpZip)) {
                unlink($tmpZip);
            }
        }

        $sha256 = hash('sha256', $zipBytes);
        $sha1 = hash('sha1', $zipBytes);
        self::publishImmutable($distDir.'/'.$sha256.'.zip', $zipBytes);

        $entry = $composerJson;
        $entry['version'] = $version;
        $entry['dist'] = [
            'type' => 'zip',
            'url' => "file:///dist/{$sha256}.zip",
            'reference' => $originCommit,
            'shasum' => $sha1,
        ];
        unset($entry['repositories']);
        ksort($entry, SORT_STRING);

        $packages[$canonicalName] = [$version => $entry];
        $requires = is_array($composerJson['require'] ?? null) ? $composerJson['require'] : [];
        ksort($requires, SORT_STRING);

        $origins[$canonicalName] = [
            'url' => $originUrl,
            'path' => $relPath,
            'commit' => $originCommit,
            'version' => $version,
            'sha256' => $sha256,
            'sha1' => $sha1,
            'license' => $license,
            'requires' => $requires,
            'bytes' => strlen($zipBytes),
        ];
    }

    /** @return array<string, mixed> */
    private static function readPackageComposer(string $pkgDir): array
    {
        $path = $pkgDir.'/composer.json';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Missing composer.json in {$pkgDir}");
        }
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException("Invalid JSON in {$path}");
        }
        /** @var array<string, mixed> $data */

        return $data;
    }

    private static function publishImmutable(string $path, string $data): void
    {
        if (is_file($path)) {
            $existing = file_get_contents($path);
            if ($existing !== $data) {
                throw new RuntimeException("Immutable artifact drift at {$path}");
            }

            return;
        }
        if (file_put_contents($path, $data) !== strlen($data)) {
            throw new RuntimeException("Failed writing {$path}");
        }
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Expected non-empty string for {$label}");
        }

        return $value;
    }
}
