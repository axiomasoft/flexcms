<?php

declare(strict_types=1);

namespace Flex\Release;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

$autoloadPath = dirname(__DIR__, 2).'/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}
require_once __DIR__.'/PlatformDistCrypto.php';

/**
 * Fail-closed verifier for signed Composer `type: "artifact"` `platform-dist` bundles.
 *
 * Checks Ed25519 signatures over `flexcms.platform-dist.v1\0` + RFC 8785 JCS digest
 * for BOTH `manifest.json` and `packages.json`, enforces trust-profile key policy
 * (`--profile=prod` rejects `pipeline-*` and `dev-*`; `--profile=pipeline` rejects `dev-*`),
 * verifies every `.zip` archive matches its manifest SHA-256/SHA-1/size, stamps `"version"`,
 * strips `"repositories"`, and forbids unmanifested files under `dist/`.
 */
final class PlatformDistVerifier
{
    /**
     * @param  array{
     *     dir: string,
     *     profile?: string,
     *     keyringPath?: string,
     *     minVersion?: ?string,
     *     now?: ?DateTimeImmutable
     * }  $options
     * @return array{
     *     dir: string,
     *     profile: string,
     *     keyId: string,
     *     distVersion: string,
     *     sourceCommit: string,
     *     packageCount: int
     * }
     */
    public static function verify(array $options): array
    {
        $dir = rtrim($options['dir'], '/');
        $profile = $options['profile'] ?? 'prod';
        $keyringPath = $options['keyringPath'] ?? (dirname(__DIR__, 2).'/trust/keys.json');
        $now = $options['now'] ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if (! in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
            throw new RuntimeException("Unsupported profile '{$profile}' (expected prod, pipeline, or dev).");
        }
        if (! is_dir($dir) || is_link($dir)) {
            throw new RuntimeException("platform-dist directory missing or invalid: {$dir}");
        }

        foreach (['manifest.json', 'manifest.json.sig', 'packages.json', 'packages.json.sig'] as $required) {
            $path = $dir.'/'.$required;
            if (! is_file($path) || is_link($path)) {
                throw new RuntimeException("Missing required file in platform-dist: {$required}");
            }
        }
        $distSubdir = $dir.'/dist';
        if (! is_dir($distSubdir) || is_link($distSubdir)) {
            throw new RuntimeException('Missing dist/ directory in platform-dist.');
        }

        $keyring = PlatformDistCrypto::loadKeyring($keyringPath);

        $manifestBytes = self::readFile($dir.'/manifest.json');
        $manifestSig = self::decodeJsonObject(self::readFile($dir.'/manifest.json.sig'), 'manifest.json.sig');
        $packagesBytes = self::readFile($dir.'/packages.json');
        $packagesSig = self::decodeJsonObject(self::readFile($dir.'/packages.json.sig'), 'packages.json.sig');

        $manifestKeyId = PlatformDistCrypto::verifyJsonSignature('manifest.json', $manifestBytes, $manifestSig, $keyring, $profile, $now);
        $packagesKeyId = PlatformDistCrypto::verifyJsonSignature('packages.json', $packagesBytes, $packagesSig, $keyring, $profile, $now);

        if ($manifestKeyId !== $packagesKeyId) {
            throw new RuntimeException("Signature key_id mismatch between manifest.json ({$manifestKeyId}) and packages.json ({$packagesKeyId}).");
        }

        $manifest = self::decodeJsonObject($manifestBytes, 'manifest.json');
        if (($manifest['format'] ?? null) !== PlatformDistCrypto::MANIFEST_FORMAT) {
            throw new RuntimeException('Unsupported platform-dist manifest format.');
        }
        if (($manifest['local_channel'] ?? null) !== 'artifact') {
            throw new RuntimeException('platform-dist local_channel must be "artifact".');
        }
        if (($manifest['canonicalization'] ?? null) !== PlatformDistCrypto::CANONICALIZATION) {
            throw new RuntimeException('platform-dist canonicalization must be "rfc8785-jcs".');
        }
        if (($manifest['signature_domain_prefix'] ?? null) !== PlatformDistCrypto::SIGNATURE_DOMAIN_PREFIX_DISPLAY) {
            throw new RuntimeException('platform-dist signature_domain_prefix mismatch.');
        }

        $distVersion = self::requireString($manifest['dist_version'] ?? null, 'manifest.dist_version');
        if (! PlatformDistCrypto::isValidSemver($distVersion)) {
            throw new RuntimeException("Invalid dist_version SemVer: '{$distVersion}'.");
        }
        $minVersion = $options['minVersion'] ?? null;
        if ($minVersion !== null && $minVersion !== '') {
            PlatformDistCrypto::assertMonotonicVersion($distVersion, $minVersion);
        }

        $sourceCommit = self::requireString($manifest['source_commit'] ?? null, 'manifest.source_commit');
        if (preg_match('/^[0-9a-f]{40}$/', $sourceCommit) !== 1) {
            throw new RuntimeException("Invalid manifest source_commit: '{$sourceCommit}'.");
        }

        $allowedVendors = ['packman', 'azguard', 'tenant', 'vaulter', 'chatom'];
        $composerVendors = is_array($manifest['composer_vendors'] ?? null) ? $manifest['composer_vendors'] : [];
        $vendorNames = [];
        foreach ($composerVendors as $vEntry) {
            if (is_array($vEntry) && is_string($vEntry['name'] ?? null)) {
                $vendorNames[] = $vEntry['name'];
            }
        }
        sort($vendorNames, SORT_STRING);
        $expectedVendors = $allowedVendors;
        sort($expectedVendors, SORT_STRING);
        if ($vendorNames !== $expectedVendors) {
            throw new RuntimeException('platform-dist manifest composer_vendors must match exactly the 5 base Composer vendors.');
        }

        $pjMeta = is_array($manifest['packages_json'] ?? null) ? $manifest['packages_json'] : [];
        $actualPjSha = hash('sha256', $packagesBytes);
        $actualPjJcs = PlatformDistCrypto::jcsSha256($packagesBytes);
        if (! hash_equals(self::requireString($pjMeta['sha256'] ?? null, 'manifest.packages_json.sha256'), $actualPjSha)) {
            throw new RuntimeException('manifest.json packages_json.sha256 does not match packages.json.');
        }
        if (! hash_equals(self::requireString($pjMeta['jcs_sha256'] ?? null, 'manifest.packages_json.jcs_sha256'), $actualPjJcs)) {
            throw new RuntimeException('manifest.json packages_json.jcs_sha256 does not match packages.json.');
        }

        $manifestPackages = is_array($manifest['packages'] ?? null) ? $manifest['packages'] : null;
        if ($manifestPackages === null || $manifestPackages === []) {
            throw new RuntimeException('manifest.json contains no packages.');
        }

        $packagesDoc = self::decodeJsonObject($packagesBytes, 'packages.json');
        $pubHubPackages = is_array($packagesDoc['packages'] ?? null) ? $packagesDoc['packages'] : null;
        if ($pubHubPackages === null) {
            throw new RuntimeException('packages.json must contain a "packages" object.');
        }

        $expectedFiles = [];
        foreach ($manifestPackages as $pkgName => $meta) {
            if (! is_string($pkgName) || ! is_array($meta)) {
                throw new RuntimeException('Invalid package entry in manifest.json.');
            }
            if (preg_match('~^(?:packman|azguard|vaulter|tenant|chatom|corex)/~', $pkgName) === 1
                || str_starts_with($pkgName, 'axioma-studio/')) {
                throw new RuntimeException("Forbidden legacy package found in manifest.json: '{$pkgName}'.");
            }
            if (str_starts_with($pkgName, 'axiomasoft/')) {
                $short = substr($pkgName, strlen('axiomasoft/'));
                $allowed = false;
                foreach ($allowedVendors as $vendor) {
                    if ($short === $vendor || str_starts_with($short, $vendor.'-')) {
                        $allowed = true;
                        break;
                    }
                }
                if (! $allowed) {
                    throw new RuntimeException("Unlisted vendor package found in manifest.json: '{$pkgName}'.");
                }
            } elseif (! str_starts_with($pkgName, 'flexcms/')) {
                throw new RuntimeException("External package found in manifest.json: '{$pkgName}'.");
            }

            $relFile = self::requireString($meta['file'] ?? null, "packages[{$pkgName}].file");
            if (! str_starts_with($relFile, 'dist/') || str_contains($relFile, '..')) {
                throw new RuntimeException("Unsafe archive path for '{$pkgName}': '{$relFile}'.");
            }
            $baseName = substr($relFile, strlen('dist/'));
            if ($baseName === '' || str_contains($baseName, '/') || ! str_ends_with($baseName, '.zip')) {
                throw new RuntimeException("Invalid archive filename for '{$pkgName}': '{$relFile}'.");
            }
            if (isset($expectedFiles[$baseName])) {
                throw new RuntimeException("Duplicate archive file referenced in manifest.json: '{$baseName}'.");
            }
            $expectedFiles[$baseName] = true;

            $zipPath = $distSubdir.'/'.$baseName;
            if (! is_file($zipPath) || is_link($zipPath)) {
                throw new RuntimeException("Missing or symlinked archive file: {$relFile}");
            }

            $bytes = self::readFile($zipPath);
            $expectedBytes = $meta['bytes'] ?? null;
            if (! is_int($expectedBytes) || strlen($bytes) !== $expectedBytes) {
                throw new RuntimeException("Byte size mismatch for archive '{$relFile}'.");
            }
            $expectedSha256 = self::requireString($meta['sha256'] ?? null, "packages[{$pkgName}].sha256");
            if (! hash_equals($expectedSha256, hash('sha256', $bytes))) {
                throw new RuntimeException("SHA-256 mismatch for archive '{$relFile}'.");
            }
            $expectedSha1 = self::requireString($meta['sha1'] ?? null, "packages[{$pkgName}].sha1");
            if (! hash_equals($expectedSha1, hash('sha1', $bytes))) {
                throw new RuntimeException("SHA-1 mismatch for archive '{$relFile}'.");
            }

            $version = self::requireString($meta['version'] ?? null, "packages[{$pkgName}].version");
            self::verifyZipComposerJson($zipPath, $pkgName, $version);

            $pjVersions = $pubHubPackages[$pkgName] ?? null;
            if (! is_array($pjVersions) || ! is_array($pjVersions[$version] ?? null)) {
                throw new RuntimeException("Package '{$pkgName}:{$version}' missing from packages.json.");
            }
            $pjEntry = $pjVersions[$version];
            $distMeta = is_array($pjEntry['dist'] ?? null) ? $pjEntry['dist'] : [];
            $distUrl = self::requireString($distMeta['url'] ?? null, "packages.json[{$pkgName}][{$version}].dist.url");
            if (! str_starts_with($distUrl, 'https://')) {
                throw new RuntimeException("PubHub dist.url must use https:// for '{$pkgName}' (got '{$distUrl}').");
            }
            if (array_key_exists('repositories', $pjEntry)) {
                throw new RuntimeException("packages.json entry for '{$pkgName}' must not contain 'repositories'.");
            }
            if (! hash_equals($expectedSha1, self::requireString($distMeta['shasum'] ?? null, "packages.json[{$pkgName}][{$version}].dist.shasum"))) {
                throw new RuntimeException("packages.json shasum mismatch for '{$pkgName}'.");
            }
        }

        // Ensure packages.json has no extra unmanifested packages.
        if (count($pubHubPackages) !== count($manifestPackages)) {
            throw new RuntimeException('packages.json package count does not match manifest.json.');
        }

        // Ensure dist/ has zero unmanifested files or subdirectories.
        $it = new FilesystemIterator($distSubdir, FilesystemIterator::SKIP_DOTS);
        foreach ($it as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }
            $name = $entry->getFilename();
            if ($entry->isLink() || ! $entry->isFile()) {
                throw new RuntimeException("Unexpected non-file entry in dist/: {$name}");
            }
            if (! isset($expectedFiles[$name])) {
                throw new RuntimeException("Unmanifested file found in dist/: {$name}");
            }
        }

        return [
            'dir' => $dir,
            'profile' => $profile,
            'keyId' => $manifestKeyId,
            'distVersion' => $distVersion,
            'sourceCommit' => $sourceCommit,
            'packageCount' => count($manifestPackages),
        ];
    }

    private static function verifyZipComposerJson(string $zipPath, string $expectedName, string $expectedVersion): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException("Corrupt zip archive: {$zipPath}");
        }

        try {
            $rawComposer = $zip->getFromName('composer.json');
            if (! is_string($rawComposer)) {
                throw new RuntimeException("Archive '{$zipPath}' is missing root composer.json.");
            }
            $composer = self::decodeJsonObject($rawComposer, "{$zipPath}:composer.json");
            if (($composer['name'] ?? null) !== $expectedName) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json name mismatch (expected '{$expectedName}').");
            }
            if (($composer['version'] ?? null) !== $expectedVersion) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json version mismatch (expected '{$expectedVersion}').");
            }
            if (array_key_exists('repositories', $composer)) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json must not contain 'repositories'.");
            }
        } finally {
            $zip->close();
        }
    }

    private static function readFile(string $path): string
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException("Unreadable file: {$path}");
        }

        return $bytes;
    }

    /** @return array<string, mixed> */
    private static function decodeJsonObject(string $raw, string $label): array
    {
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException("Expected JSON object in {$label}.");
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Expected non-empty string for {$label}.");
        }

        return $value;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $opts = getopt('', [
        'dir:',
        'profile:',
        'keyring:',
        'min-version:',
        'now:',
        'json',
    ]);

    $dir = isset($opts['dir']) && is_string($opts['dir']) ? $opts['dir'] : '';
    if ($dir === '') {
        fwrite(STDERR, "Usage: php tools/release/verify-platform-dist.php --dir=<path> [--profile=prod|pipeline|dev] [--keyring=<path>] [--min-version=<semver>] [--now=<rfc3339>] [--json]\n");
        exit(2);
    }

    try {
        $now = isset($opts['now']) && is_string($opts['now'])
            ? PlatformDistCrypto::parseUtcTimestamp($opts['now'], '--now')
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $result = PlatformDistVerifier::verify([
            'dir' => $dir,
            'profile' => isset($opts['profile']) && is_string($opts['profile']) ? $opts['profile'] : 'prod',
            'keyringPath' => isset($opts['keyring']) && is_string($opts['keyring']) ? $opts['keyring'] : (dirname(__DIR__, 2).'/trust/keys.json'),
            'minVersion' => isset($opts['min-version']) && is_string($opts['min-version']) ? $opts['min-version'] : null,
            'now' => $now,
        ]);

        if (array_key_exists('json', $opts)) {
            echo json_encode(['ok' => true] + $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        } else {
            echo sprintf(
                "OK: platform-dist v%s (%s) verified under profile=%s key=%s packages=%d\n",
                $result['distVersion'],
                substr($result['sourceCommit'], 0, 8),
                $result['profile'],
                $result['keyId'],
                $result['packageCount'],
            );
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'FAIL: '.$e->getMessage()."\n");
        exit(1);
    }
}
