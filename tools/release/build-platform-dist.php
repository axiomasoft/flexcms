<?php

declare(strict_types=1);

namespace Flex\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

$autoloadPath = dirname(__DIR__, 2).'/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}
require_once __DIR__.'/PlatformDistCrypto.php';

/**
 * Hermetic, deterministic offline Composer `type: "artifact"` distribution builder.
 *
 * - Builds strictly from `git archive <source_commit>` and refuses dirty working trees.
 * - Packs both `core/*` (plus `bootstrapper/` when present) and `packages/*`, plus the
 *   5 base Composer vendors (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`).
 * - Verifies `themeply` provenance with zero fixture fallback.
 * - Enforces per-layer license allowlist and monotonic SemVer `dist_version`.
 * - Stamps `"version"`, strips `"repositories"`, and writes atomically (tmp + rename).
 * - Separates unsigned deterministic `build` from Ed25519 `sign` over RFC 8785 JCS.
 */
final class PlatformDistBuilder
{
    public const int FIXED_MTIME = 315532800; // 1980-01-01 00:00:00 UTC

    public const string DEFAULT_DIST_VERSION = '3.0.0';

    public const string DEFAULT_PUBHUB_BASE_URL = 'https://pubhub.flexcms.dev/platform-dist';

    /** @var list<string> */
    private const array BASE_COMPOSER_VENDORS = [
        'packman',
        'azguard',
        'tenant',
        'vaulter',
        'chatom',
    ];

    /** @var list<string> */
    private const array ALLOWED_AXIOMASOFT_VENDORS = [
        'packman',
        'azguard',
        'tenant',
        'vaulter',
        'chatom',
    ];

    /** @var list<string> */
    private const array EXCLUDED_PACKAGE_DIRS = [
        'tests',
        'Fixtures',
        'node_modules',
        'vendor',
        '.git',
    ];

    /** @var list<string> */
    private const array DEFAULT_PLATFORM_PROPRIETARY = [
        'flexcms/bootstrapper',
        'flexcms/extensions',
        'flexcms/identity',
        'flexcms/setup',
        'flexcms/system',
        'flexcms/trust',
    ];

    /**
     * @param  array{
     *     repoRoot: string,
     *     sourceCommit?: string,
     *     outputDir: string,
     *     distVersion?: ?string,
     *     previousVersion?: ?string,
     *     strictBump?: bool,
     *     lockFile?: ?string,
     *     mode?: string,
     *     signingKeyPath?: ?string,
     *     keyId?: ?string,
     *     keyringPath?: ?string,
     *     pubhubBaseUrl?: string
     * }  $options
     * @return array{
     *     outputDir: string,
     *     sourceCommit: string,
     *     distVersion: string,
     *     signed: bool,
     *     keyId: ?string,
     *     packageCount: int,
     *     manifestSha256: string,
     *     packagesJsonSha256: string
     * }
     */
    public static function run(array $options): array
    {
        $repoRoot = rtrim($options['repoRoot'], '/');
        $outputDir = rtrim($options['outputDir'], '/');
        $mode = $options['mode'] ?? 'auto';
        $keyringPath = $options['keyringPath'] ?? ($repoRoot.'/trust/keys.json');
        $signingKeyPath = $options['signingKeyPath'] ?? null;
        $keyIdOpt = $options['keyId'] ?? null;

        if ($signingKeyPath === null || $signingKeyPath === '') {
            $envKey = getenv('ECO_SIGNING_KEY');
            if (is_string($envKey) && $envKey !== '') {
                $signingKeyPath = $envKey;
            }
        }

        if ($mode === 'auto') {
            $mode = ($signingKeyPath !== null && $signingKeyPath !== '') ? 'build-and-sign' : 'build';
        }
        if (! in_array($mode, ['build', 'sign', 'build-and-sign'], true)) {
            throw new RuntimeException("Unsupported mode '{$mode}' (expected build, sign, or build-and-sign).");
        }

        if ($mode === 'sign') {
            if ($signingKeyPath === null || $signingKeyPath === '') {
                throw new RuntimeException('Signing key is required in --mode=sign (pass --signing-key or set ECO_SIGNING_KEY).');
            }
            $keyId = self::signExistingDir($outputDir, $signingKeyPath, $keyringPath, $keyIdOpt);
            $manifestRaw = self::readFile($outputDir.'/manifest.json');
            $packagesRaw = self::readFile($outputDir.'/packages.json');
            $manifest = self::decodeJsonObject($manifestRaw, 'manifest.json');
            $packages = is_array($manifest['packages'] ?? null) ? $manifest['packages'] : [];

            return [
                'outputDir' => $outputDir,
                'sourceCommit' => self::requireString($manifest['source_commit'] ?? null, 'manifest.source_commit'),
                'distVersion' => self::requireString($manifest['dist_version'] ?? null, 'manifest.dist_version'),
                'signed' => true,
                'keyId' => $keyId,
                'packageCount' => count($packages),
                'manifestSha256' => hash('sha256', $manifestRaw),
                'packagesJsonSha256' => hash('sha256', $packagesRaw),
            ];
        }

        $pubhubBaseUrl = rtrim($options['pubhubBaseUrl'] ?? self::DEFAULT_PUBHUB_BASE_URL, '/');
        if (! str_starts_with($pubhubBaseUrl, 'https://')) {
            throw new RuntimeException("PubHub base URL must use https:// scheme (got '{$pubhubBaseUrl}').");
        }

        $lockFile = $options['lockFile'] ?? null;
        $floorVersion = $options['previousVersion'] ?? null;
        $distVersion = $options['distVersion'] ?? null;

        if ($lockFile !== null && $lockFile !== '' && is_file($lockFile)) {
            $lockData = self::decodeJsonObject(self::readFile($lockFile), $lockFile);
            $lockedVer = is_string($lockData['dist_version'] ?? null)
                ? $lockData['dist_version']
                : (is_string($lockData['version'] ?? null) ? $lockData['version'] : null);
            if ($lockedVer !== null && $floorVersion === null) {
                $floorVersion = $lockedVer;
            }
            if ($distVersion === null && $lockedVer !== null) {
                $distVersion = $lockedVer;
            }
        }

        $distVersion ??= self::DEFAULT_DIST_VERSION;
        if (! PlatformDistCrypto::isValidSemver($distVersion)) {
            throw new RuntimeException("Invalid SemVer dist_version: '{$distVersion}'.");
        }
        if ($floorVersion !== null && $floorVersion !== '') {
            PlatformDistCrypto::assertMonotonicVersion($distVersion, $floorVersion, $options['strictBump'] ?? false);
        }

        if ($mode === 'build-and-sign' && ($signingKeyPath === null || $signingKeyPath === '')) {
            throw new RuntimeException('Signing key is required for build-and-sign mode (pass --signing-key, set ECO_SIGNING_KEY, or pass --mode=build).');
        }

        // 1. Refuse dirty working tree and resolve source commit SHA.
        self::assertCleanWorkingTree($repoRoot);
        $sourceRef = $options['sourceCommit'] ?? 'HEAD';
        $sourceCommit = self::resolveCommitSha($repoRoot, $sourceRef);

        $parentDir = dirname($outputDir);
        if (! is_dir($parentDir) && ! mkdir($parentDir, 0755, true) && ! is_dir($parentDir)) {
            throw new RuntimeException("Unable to create parent output directory: {$parentDir}");
        }

        $tmpWork = $parentDir.'/.platform-dist-work-'.getmypid().'-'.bin2hex(random_bytes(4));
        $archiveDir = $tmpWork.'/src';
        $tarPath = $tmpWork.'/source.tar';
        $stagingDir = $parentDir.'/.platform-dist-stage-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($archiveDir, 0755, true);
        mkdir($stagingDir.'/dist', 0755, true);

        try {
            // 2. Extract hermetically from git archive <source_commit>.
            self::exportGitArchive($repoRoot, $sourceCommit, $tarPath, $archiveDir);

            // 3. Load allowlists & extra/manifest.json from the extracted commit.
            $allowlist = self::loadLicenseAllowlist($archiveDir);
            $extraManifest = self::decodeJsonObject(self::readFile($archiveDir.'/extra/manifest.json'), 'extra/manifest.json');
            $vendors = is_array($extraManifest['vendors'] ?? null) ? $extraManifest['vendors'] : [];

            // 4. Verify npm vendor (themeply) strictly inside the archive — ZERO fixture fallback.
            $npmVendors = self::verifyAndCollectNpmVendors($archiveDir, $vendors);

            // 5. Discover all first-party packages (core/*, bootstrapper, packages/*) and 5 Composer vendors.
            $discovered = self::discoverPackages($archiveDir, $vendors, $distVersion);

            /** @var array<string, string> $firstPartyVersions */
            $firstPartyVersions = [];
            foreach ($discovered['packages'] as $pkg) {
                if (in_array($pkg['layer'], ['foundation', 'platform', 'cms'], true)) {
                    $firstPartyVersions[$pkg['name']] = $pkg['version'];
                }
            }

            // 6. Validate licenses, layers, forbidden prefixes, and pack deterministic ZIPs.
            /** @var array<string, array<string, array<string, mixed>>> $pubHubPackages */
            $pubHubPackages = [];
            /** @var array<string, array<string, mixed>> $manifestPackages */
            $manifestPackages = [];
            $seenNames = [];

            foreach ($discovered['packages'] as $pkg) {
                $name = $pkg['name'];
                if (isset($seenNames[$name])) {
                    throw new RuntimeException("Duplicate package in platform-dist: {$name}");
                }
                $seenNames[$name] = true;

                self::assertAllowedPackageName($name);
                self::assertAllowedLicense($name, $pkg['layer'], $pkg['license'], $allowlist);

                $slug = str_replace('/', '-', $name);
                $zipFilename = "{$slug}-{$pkg['version']}.zip";
                $zipPath = $stagingDir.'/dist/'.$zipFilename;

                $normalizedComposer = self::normalizeComposerJson(
                    composerJson: $pkg['composerJson'],
                    version: $pkg['version'],
                    firstPartyVersions: $firstPartyVersions,
                    isFirstParty: $pkg['layer'] !== 'vendor',
                );

                $zipMeta = self::packPackageZip($pkg['absDir'], $zipPath, $normalizedComposer);

                $manifestPackages[$name] = [
                    'file' => 'dist/'.$zipFilename,
                    'version' => $pkg['version'],
                    'layer' => $pkg['layer'],
                    'license' => $pkg['license'],
                    'path' => $pkg['relPath'],
                    'sha256' => $zipMeta['sha256'],
                    'sha1' => $zipMeta['sha1'],
                    'bytes' => $zipMeta['bytes'],
                ];

                $pubHubEntry = $normalizedComposer;
                $pubHubEntry['dist'] = [
                    'type' => 'zip',
                    'url' => "{$pubhubBaseUrl}/dist/{$zipFilename}",
                    'reference' => $pkg['originCommit'] ?? $sourceCommit,
                    'shasum' => $zipMeta['sha1'],
                ];
                ksort($pubHubEntry, SORT_STRING);
                $pubHubPackages[$name] = [$pkg['version'] => $pubHubEntry];
            }

            ksort($manifestPackages, SORT_STRING);
            ksort($pubHubPackages, SORT_STRING);

            // 7. Write deterministic packages.json (PubHub HTTPS URLs) and manifest.json.
            $packagesJsonBytes = json_encode(
                PlatformDistCrypto::sortKeysRecursive(['packages' => $pubHubPackages]),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )."\n";
            PlatformDistCrypto::atomicWriteFile($stagingDir.'/packages.json', $packagesJsonBytes);

            $packagesJsonSha = hash('sha256', $packagesJsonBytes);
            $packagesJsonJcsSha = PlatformDistCrypto::jcsSha256($packagesJsonBytes);

            $manifest = [
                'format' => PlatformDistCrypto::MANIFEST_FORMAT,
                'dist_version' => $distVersion,
                'source_commit' => $sourceCommit,
                'signature_algorithm' => PlatformDistCrypto::ALGORITHM,
                'signature_domain_prefix' => PlatformDistCrypto::SIGNATURE_DOMAIN_PREFIX_DISPLAY,
                'canonicalization' => PlatformDistCrypto::CANONICALIZATION,
                'local_channel' => 'artifact',
                'packages_json' => [
                    'file' => 'packages.json',
                    'sha256' => $packagesJsonSha,
                    'jcs_sha256' => $packagesJsonJcsSha,
                    'bytes' => strlen($packagesJsonBytes),
                ],
                'composer_vendors' => $discovered['composerVendors'],
                'npm_vendors' => $npmVendors,
                'packages' => $manifestPackages,
            ];
            $manifestBytes = json_encode(
                PlatformDistCrypto::sortKeysRecursive($manifest),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )."\n";
            PlatformDistCrypto::atomicWriteFile($stagingDir.'/manifest.json', $manifestBytes);

            // 8. Optionally sign both manifest.json and packages.json before atomic publish.
            $signed = false;
            $keyId = null;
            if ($mode === 'build-and-sign') {
                $keyId = self::signExistingDir($stagingDir, $signingKeyPath, $keyringPath, $keyIdOpt);
                $signed = true;
            }

            // 9. Atomically replace output directory.
            PlatformDistCrypto::atomicReplaceDir($stagingDir, $outputDir);

            return [
                'outputDir' => $outputDir,
                'sourceCommit' => $sourceCommit,
                'distVersion' => $distVersion,
                'signed' => $signed,
                'keyId' => $keyId,
                'packageCount' => count($manifestPackages),
                'manifestSha256' => hash('sha256', $manifestBytes),
                'packagesJsonSha256' => $packagesJsonSha,
            ];
        } finally {
            PlatformDistCrypto::removeDir($tmpWork);
            PlatformDistCrypto::removeDir($stagingDir);
        }
    }

    public static function signExistingDir(
        string $distDir,
        string $signingKeyPath,
        string $keyringPath,
        ?string $explicitKeyId = null,
    ): string {
        $distDir = rtrim($distDir, '/');
        $manifestBytes = self::readFile($distDir.'/manifest.json');
        $packagesBytes = self::readFile($distDir.'/packages.json');

        $keyring = PlatformDistCrypto::loadKeyring($keyringPath);
        $keypair = PlatformDistCrypto::parseEd25519PrivateKey($signingKeyPath);
        $keyId = PlatformDistCrypto::resolveKeyIdForPublicKey($keyring, $keypair['publicKey'], $explicitKeyId);

        $manifestSig = PlatformDistCrypto::signJsonFile('manifest.json', $manifestBytes, $keyId, $keypair['secretKey']);
        $packagesSig = PlatformDistCrypto::signJsonFile('packages.json', $packagesBytes, $keyId, $keypair['secretKey']);

        PlatformDistCrypto::atomicWriteFile(
            $distDir.'/manifest.json.sig',
            json_encode($manifestSig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );
        PlatformDistCrypto::atomicWriteFile(
            $distDir.'/packages.json.sig',
            json_encode($packagesSig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        return $keyId;
    }

    private static function assertCleanWorkingTree(string $repoRoot): void
    {
        $status = self::runCmd([
            'git',
            '-c',
            'safe.directory=*',
            '-C',
            $repoRoot,
            'status',
            '--porcelain',
            '--untracked-files=normal',
        ]);
        if (trim($status) !== '') {
            throw new RuntimeException("Refusing to build platform-dist from dirty working tree:\n".trim($status));
        }
    }

    private static function resolveCommitSha(string $repoRoot, string $ref): string
    {
        $sha = trim(self::runCmd([
            'git',
            '-c',
            'safe.directory=*',
            '-C',
            $repoRoot,
            'rev-parse',
            '--verify',
            $ref.'^{commit}',
        ]));
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            throw new RuntimeException("Invalid resolved commit SHA for '{$ref}': '{$sha}'");
        }

        return $sha;
    }

    private static function exportGitArchive(string $repoRoot, string $commitSha, string $tarPath, string $destDir): void
    {
        self::runCmd([
            'git',
            '-c',
            'safe.directory=*',
            '-C',
            $repoRoot,
            'archive',
            '--format=tar',
            '--output='.$tarPath,
            $commitSha,
        ]);
        self::runCmd(['tar', '-xf', $tarPath, '-C', $destDir]);
    }

    /**
     * @return array{
     *     foundation: list<string>,
     *     platform: list<string>,
     *     platformProprietaryPackages: list<string>,
     *     cms: list<string>,
     *     vendor: list<string>
     * }
     */
    private static function loadLicenseAllowlist(string $archiveDir): array
    {
        $default = [
            'foundation' => ['MIT'],
            'platform' => ['MIT'],
            'platformProprietaryPackages' => self::DEFAULT_PLATFORM_PROPRIETARY,
            'cms' => ['proprietary'],
            'vendor' => ['MIT'],
        ];

        $editionPath = $archiveDir.'/editions/platform-core/edition.json';
        if (! is_file($editionPath)) {
            return $default;
        }

        $edition = self::decodeJsonObject(self::readFile($editionPath), 'editions/platform-core/edition.json');
        $raw = $edition['licenseAllowlist'] ?? null;
        if (! is_array($raw)) {
            return $default;
        }

        return [
            'foundation' => self::stringList($raw['foundation'] ?? $default['foundation'], 'licenseAllowlist.foundation'),
            'platform' => self::stringList($raw['platform'] ?? $default['platform'], 'licenseAllowlist.platform'),
            'platformProprietaryPackages' => self::stringList($raw['platformProprietaryPackages'] ?? $default['platformProprietaryPackages'], 'licenseAllowlist.platformProprietaryPackages'),
            'cms' => self::stringList($raw['cms'] ?? $default['cms'], 'licenseAllowlist.cms'),
            'vendor' => self::stringList($raw['vendor'] ?? $default['vendor'], 'licenseAllowlist.vendor'),
        ];
    }

    /**
     * @param  array<mixed>  $vendors
     * @return list<array{name: string, package: string, commit: string, license: string}>
     */
    private static function verifyAndCollectNpmVendors(string $archiveDir, array $vendors): array
    {
        $themeplySpec = is_array($vendors['themeply'] ?? null) ? $vendors['themeply'] : null;
        if ($themeplySpec === null) {
            throw new RuntimeException('Missing npm vendor "themeply" in extra/manifest.json.');
        }

        $themeplyDir = $archiveDir.'/extra/vendors/themeply';
        if (! is_dir($themeplyDir) || is_link($themeplyDir)) {
            throw new RuntimeException('Missing extra/vendors/themeply inside git archive (fixture fallback is forbidden).');
        }

        $lockPath = $themeplyDir.'/pnpm-lock.yaml';
        if (isset($themeplySpec['lockSha256']) && is_string($themeplySpec['lockSha256'])) {
            if (! is_file($lockPath)) {
                throw new RuntimeException('Missing extra/vendors/themeply/pnpm-lock.yaml inside git archive.');
            }
            $actualLockSha = hash_file('sha256', $lockPath);
            if (! is_string($actualLockSha) || ! hash_equals($themeplySpec['lockSha256'], $actualLockSha)) {
                throw new RuntimeException('themeply pnpm-lock.yaml SHA-256 mismatch inside git archive.');
            }
        }

        $entrySha = isset($themeplySpec['entrySha256']) && is_string($themeplySpec['entrySha256']) ? $themeplySpec['entrySha256'] : null;
        if ($entrySha !== null) {
            $themeJsonPath = $archiveDir.'/config/platform/theme.json';
            if (is_file($themeJsonPath)) {
                $themeMeta = self::decodeJsonObject(self::readFile($themeJsonPath), 'config/platform/theme.json');
                $entryRel = is_string($themeMeta['entry'] ?? null) ? $themeMeta['entry'] : null;
                if ($entryRel !== null) {
                    $entryPath = $themeplyDir.'/'.$entryRel;
                    $actualEntrySha = is_file($entryPath) ? hash_file('sha256', $entryPath) : false;
                    if (! is_string($actualEntrySha) || ! hash_equals($entrySha, $actualEntrySha)) {
                        throw new RuntimeException('themeply CSS entry SHA-256 mismatch inside git archive.');
                    }
                }
            }
        }

        return [[
            'name' => 'themeply',
            'package' => is_string($themeplySpec['package'] ?? null) ? $themeplySpec['package'] : '@themeply/css',
            'commit' => self::requireString($themeplySpec['commit'] ?? null, 'vendors.themeply.commit'),
            'license' => self::requireString($themeplySpec['license'] ?? null, 'vendors.themeply.license'),
        ]];
    }

    /**
     * @param  array<mixed>  $vendors
     * @return array{
     *     packages: list<array{
     *         name: string,
     *         version: string,
     *         layer: string,
     *         license: string,
     *         relPath: string,
     *         absDir: string,
     *         originCommit: ?string,
     *         composerJson: array<string, mixed>
     *     }>,
     *     composerVendors: list<array{name: string, commit: string, version: string, license: string}>
     * }
     */
    private static function discoverPackages(string $archiveDir, array $vendors, string $distVersion): array
    {
        $packages = [];
        $composerVendors = [];

        // 1. core/*
        $coreDirs = glob($archiveDir.'/core/*', GLOB_ONLYDIR);
        if ($coreDirs === false) {
            throw new RuntimeException('Unable to enumerate core/* inside git archive.');
        }
        sort($coreDirs, SORT_STRING);
        foreach ($coreDirs as $pkgDir) {
            $dirName = basename($pkgDir);
            if ($dirName === 'chat') {
                throw new RuntimeException('Legacy core/chat directory must not exist.');
            }
            $meta = self::decodeJsonObject(self::readFile($pkgDir.'/composer.json'), "core/{$dirName}/composer.json");
            $extra = is_array($meta['extra'] ?? null) ? $meta['extra'] : [];
            $flex = is_array($extra['flexcms'] ?? null) ? $extra['flexcms'] : [];
            $layer = self::requireString($flex['layer'] ?? null, "core/{$dirName} extra.flexcms.layer");
            if (! in_array($layer, ['foundation', 'platform'], true)) {
                throw new RuntimeException("core/{$dirName} must declare layer foundation or platform (got '{$layer}').");
            }
            $packages[] = [
                'name' => self::requireString($meta['name'] ?? null, "core/{$dirName} name"),
                'version' => $distVersion,
                'layer' => $layer,
                'license' => self::extractLicense($meta, "core/{$dirName}"),
                'relPath' => "core/{$dirName}",
                'absDir' => $pkgDir,
                'originCommit' => null,
                'composerJson' => $meta,
            ];
        }

        // 2. bootstrapper/ (Stage-1 zero-dep installer package required by flexcms/setup)
        $bootstrapperDir = $archiveDir.'/bootstrapper';
        if (is_file($bootstrapperDir.'/composer.json')) {
            $meta = self::decodeJsonObject(self::readFile($bootstrapperDir.'/composer.json'), 'bootstrapper/composer.json');
            $packages[] = [
                'name' => self::requireString($meta['name'] ?? null, 'bootstrapper name'),
                'version' => $distVersion,
                'layer' => 'platform',
                'license' => self::extractLicense($meta, 'bootstrapper'),
                'relPath' => 'bootstrapper',
                'absDir' => $bootstrapperDir,
                'originCommit' => null,
                'composerJson' => $meta,
            ];
        }

        // 3. packages/*
        $cmsDirs = glob($archiveDir.'/packages/*', GLOB_ONLYDIR);
        if ($cmsDirs === false) {
            throw new RuntimeException('Unable to enumerate packages/* inside git archive.');
        }
        sort($cmsDirs, SORT_STRING);
        foreach ($cmsDirs as $pkgDir) {
            $dirName = basename($pkgDir);
            $meta = self::decodeJsonObject(self::readFile($pkgDir.'/composer.json'), "packages/{$dirName}/composer.json");
            $extra = is_array($meta['extra'] ?? null) ? $meta['extra'] : [];
            $flex = is_array($extra['flexcms'] ?? null) ? $extra['flexcms'] : [];
            $layer = self::requireString($flex['layer'] ?? null, "packages/{$dirName} extra.flexcms.layer");
            if ($layer !== 'cms') {
                throw new RuntimeException("packages/{$dirName} must declare layer 'cms' (got '{$layer}').");
            }
            $packages[] = [
                'name' => self::requireString($meta['name'] ?? null, "packages/{$dirName} name"),
                'version' => $distVersion,
                'layer' => 'cms',
                'license' => self::extractLicense($meta, "packages/{$dirName}"),
                'relPath' => "packages/{$dirName}",
                'absDir' => $pkgDir,
                'originCommit' => null,
                'composerJson' => $meta,
            ];
        }

        // 4. Exactly 5 base Composer vendors
        foreach (self::BASE_COMPOSER_VENDORS as $vendorKey) {
            $spec = is_array($vendors[$vendorKey] ?? null) ? $vendors[$vendorKey] : null;
            if ($spec === null) {
                throw new RuntimeException("Missing Composer vendor '{$vendorKey}' in extra/manifest.json.");
            }
            $vCommit = self::requireString($spec['commit'] ?? null, "vendors.{$vendorKey}.commit");
            $vVersion = self::requireString($spec['version'] ?? null, "vendors.{$vendorKey}.version");
            $vLicense = self::requireString($spec['license'] ?? null, "vendors.{$vendorKey}.license");
            $vSubdir = self::requireString($spec['subdir'] ?? null, "vendors.{$vendorKey}.subdir");
            $vPackages = is_array($spec['packages'] ?? null) ? $spec['packages'] : [];
            ksort($vPackages, SORT_STRING);

            $composerVendors[] = [
                'name' => $vendorKey,
                'commit' => $vCommit,
                'version' => $vVersion,
                'license' => $vLicense,
            ];

            foreach ($vPackages as $dirName => $canonicalName) {
                $pkgName = self::requireString($canonicalName, "vendors.{$vendorKey}.packages.{$dirName}");
                $relPath = "extra/vendors/{$vendorKey}/{$vSubdir}/{$dirName}";
                $pkgDir = $archiveDir.'/'.$relPath;
                if (! is_dir($pkgDir) || is_link($pkgDir)) {
                    throw new RuntimeException("Missing vendor package directory inside archive: {$relPath}");
                }
                $meta = self::decodeJsonObject(self::readFile($pkgDir.'/composer.json'), "{$relPath}/composer.json");
                $declaredName = self::requireString($meta['name'] ?? null, "{$relPath} name");
                if ($declaredName !== $pkgName) {
                    throw new RuntimeException("Vendor package name mismatch at {$relPath}: declared='{$declaredName}', manifest='{$pkgName}'.");
                }
                $packages[] = [
                    'name' => $pkgName,
                    'version' => $vVersion,
                    'layer' => 'vendor',
                    'license' => self::extractLicense($meta, $relPath),
                    'relPath' => $relPath,
                    'absDir' => $pkgDir,
                    'originCommit' => $vCommit,
                    'composerJson' => $meta,
                ];
            }
        }

        return [
            'packages' => $packages,
            'composerVendors' => $composerVendors,
        ];
    }

    private static function assertAllowedPackageName(string $name): void
    {
        if (preg_match('~^(?:packman|azguard|vaulter|tenant|chatom|corex)/~', $name) === 1
            || str_starts_with($name, 'axioma-studio/')) {
            throw new RuntimeException("Forbidden legacy package in platform-dist: '{$name}'.");
        }
        if (str_starts_with($name, 'axiomasoft/')) {
            $short = substr($name, strlen('axiomasoft/'));
            $allowed = false;
            foreach (self::ALLOWED_AXIOMASOFT_VENDORS as $vendor) {
                if ($short === $vendor || str_starts_with($short, $vendor.'-')) {
                    $allowed = true;
                    break;
                }
            }
            if (! $allowed) {
                throw new RuntimeException("Unlisted vendor package in platform-dist: '{$name}'.");
            }

            return;
        }
        if (! str_starts_with($name, 'flexcms/')) {
            throw new RuntimeException("External package forbidden in platform-dist: '{$name}'.");
        }
    }

    /**
     * @param  array{
     *     foundation: list<string>,
     *     platform: list<string>,
     *     platformProprietaryPackages: list<string>,
     *     cms: list<string>,
     *     vendor: list<string>
     * }  $allowlist
     */
    private static function assertAllowedLicense(string $name, string $layer, string $license, array $allowlist): void
    {
        $allowed = match ($layer) {
            'foundation' => $allowlist['foundation'],
            'platform' => in_array($name, $allowlist['platformProprietaryPackages'], true)
                ? array_values(array_unique(array_merge($allowlist['platform'], ['proprietary'])))
                : $allowlist['platform'],
            'cms' => $allowlist['cms'],
            'vendor' => $allowlist['vendor'],
            default => [],
        };

        if (! in_array($license, $allowed, true)) {
            throw new RuntimeException("Disallowed license '{$license}' for package '{$name}' in layer '{$layer}'.");
        }
    }

    /**
     * @param  array<string, mixed>  $composerJson
     * @param  array<string, string>  $firstPartyVersions
     * @return array<string, mixed>
     */
    private static function normalizeComposerJson(
        array $composerJson,
        string $version,
        array $firstPartyVersions,
        bool $isFirstParty,
    ): array {
        $entry = $composerJson;
        unset($entry['repositories']);
        $entry['version'] = $version;

        if (is_array($entry['require'] ?? null)) {
            $req = [];
            foreach ($entry['require'] as $dep => $constraint) {
                if (! is_string($dep)) {
                    continue;
                }
                if ($isFirstParty && isset($firstPartyVersions[$dep])) {
                    $req[$dep] = $firstPartyVersions[$dep];
                } elseif ($constraint === 'self.version') {
                    $req[$dep] = $version;
                } else {
                    $req[$dep] = $constraint;
                }
            }
            ksort($req, SORT_STRING);
            $entry['require'] = $req;
        }

        ksort($entry, SORT_STRING);

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $normalizedComposer
     * @return array{sha256: string, sha1: string, bytes: int}
     */
    private static function packPackageZip(string $pkgDir, string $zipPath, array $normalizedComposer): array
    {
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
                throw new RuntimeException("Symlink forbidden inside packaged directory: {$item->getPathname()}");
            }
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($pkgDir) + 1));
            $segments = explode('/', $rel);
            $excluded = false;
            foreach ($segments as $seg) {
                if (in_array($seg, self::EXCLUDED_PACKAGE_DIRS, true)) {
                    $excluded = true;
                    break;
                }
            }
            if ($excluded || ! $item->isFile()) {
                continue;
            }
            $files[$rel] = $item->getPathname();
        }
        ksort($files, SORT_STRING);

        $normalizedComposerBytes = json_encode(
            PlatformDistCrypto::sortKeysRecursive($normalizedComposer),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        $tmpZip = tempnam(sys_get_temp_dir(), 'platform-dist-zip-');
        if ($tmpZip === false) {
            throw new RuntimeException("Unable to allocate temporary zip for {$zipPath}");
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmpZip, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException("Unable to open temp zip: {$tmpZip}");
            }

            if (! array_key_exists('composer.json', $files)) {
                $files['composer.json'] = '';
                ksort($files, SORT_STRING);
            }

            foreach ($files as $rel => $absPath) {
                $bytes = $rel === 'composer.json' ? $normalizedComposerBytes : self::readFile($absPath);
                if (! $zip->addFromString($rel, $bytes)) {
                    $zip->close();
                    throw new RuntimeException("Failed adding '{$rel}' to zip archive.");
                }
                $zip->setMtimeName($rel, self::FIXED_MTIME);
                $mode = str_starts_with($rel, 'bin/') ? 0100755 : 0100644;
                $zip->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, $mode << 16);
                $zip->setCompressionName($rel, ZipArchive::CM_DEFLATE);
            }
            $zip->close();

            $zipBytes = self::readFile($tmpZip);
        } finally {
            if (is_file($tmpZip)) {
                unlink($tmpZip);
            }
        }

        PlatformDistCrypto::atomicWriteFile($zipPath, $zipBytes);

        return [
            'sha256' => hash('sha256', $zipBytes),
            'sha1' => hash('sha1', $zipBytes),
            'bytes' => strlen($zipBytes),
        ];
    }

    /** @param array<string, mixed> $meta */
    private static function extractLicense(array $meta, string $label): string
    {
        $license = $meta['license'] ?? null;
        if (! is_string($license) || trim($license) === '') {
            throw new RuntimeException("Missing or non-string license in {$label}/composer.json.");
        }

        return trim($license);
    }

    /** @param list<string> $command */
    private static function runCmd(array $command): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($command, $descriptors, $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed spawning command: '.implode(' ', $command));
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException(
                'Command failed (exit '.$code.'): '.implode(' ', $command)."\n".trim($stderr."\n".$stdout),
            );
        }

        return $stdout;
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

    /** @return list<string> */
    private static function stringList(mixed $value, string $label): array
    {
        if (! is_array($value)) {
            throw new RuntimeException("Expected string list for {$label}.");
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw new RuntimeException("Invalid non-string element in {$label}.");
            }
            $out[] = $item;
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
        'source-commit:',
        'output:',
        'repo-root:',
        'dist-version:',
        'previous-version:',
        'strict-bump',
        'lock-file:',
        'mode:',
        'unsigned',
        'signing-key:',
        'key-id:',
        'keyring:',
        'pubhub-base-url:',
        'json',
    ]);

    if (! is_array($opts)) {
        $opts = [];
    }

    $repoRoot = isset($opts['repo-root']) && is_string($opts['repo-root']) ? $opts['repo-root'] : dirname(__DIR__, 2);
    $outputDir = isset($opts['output']) && is_string($opts['output']) ? $opts['output'] : ($repoRoot.'/build/platform-dist');
    $mode = isset($opts['mode']) && is_string($opts['mode']) ? $opts['mode'] : (array_key_exists('unsigned', $opts) ? 'build' : 'auto');

    try {
        $result = PlatformDistBuilder::run([
            'repoRoot' => $repoRoot,
            'sourceCommit' => isset($opts['source-commit']) && is_string($opts['source-commit']) ? $opts['source-commit'] : 'HEAD',
            'outputDir' => $outputDir,
            'distVersion' => isset($opts['dist-version']) && is_string($opts['dist-version']) ? $opts['dist-version'] : null,
            'previousVersion' => isset($opts['previous-version']) && is_string($opts['previous-version']) ? $opts['previous-version'] : null,
            'strictBump' => array_key_exists('strict-bump', $opts),
            'lockFile' => isset($opts['lock-file']) && is_string($opts['lock-file']) ? $opts['lock-file'] : null,
            'mode' => $mode,
            'signingKeyPath' => isset($opts['signing-key']) && is_string($opts['signing-key']) ? $opts['signing-key'] : null,
            'keyId' => isset($opts['key-id']) && is_string($opts['key-id']) ? $opts['key-id'] : null,
            'keyringPath' => isset($opts['keyring']) && is_string($opts['keyring']) ? $opts['keyring'] : ($repoRoot.'/trust/keys.json'),
            'pubhubBaseUrl' => isset($opts['pubhub-base-url']) && is_string($opts['pubhub-base-url']) ? $opts['pubhub-base-url'] : PlatformDistBuilder::DEFAULT_PUBHUB_BASE_URL,
        ]);

        if (array_key_exists('json', $opts)) {
            echo json_encode(['ok' => true] + $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        } else {
            echo sprintf(
                "Built platform-dist v%s (%s): %d packages, signed=%s%s -> %s\n",
                $result['distVersion'],
                substr($result['sourceCommit'], 0, 8),
                $result['packageCount'],
                $result['signed'] ? 'yes' : 'no',
                $result['keyId'] !== null ? " ({$result['keyId']})" : '',
                $result['outputDir'],
            );
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n");
        exit(1);
    }
}
