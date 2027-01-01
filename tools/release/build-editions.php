<?php

declare(strict_types=1);

namespace Flex\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

require_once __DIR__.'/EditionDistBuilder.php';
require_once __DIR__.'/LocalAutoload.php';

/**
 * Pure-PHP, 100% offline, deterministic release builder for editions:
 *   editions/cms, editions/agency
 *
 * Requires zero network, zero nested docker, zero python3, and never touches `extra/vendors/`
 * or includes `examples/*` or dev packages in production artifacts.
 */
final class BuildEditions
{
    /** @var list<string> */
    public const array EDITIONS = ['cms', 'agency'];

    /** @var list<string> */
    private const array BASE_PACKAGES = [
        'site',
        'render',
        'blocks',
        'content',
        'publication',
        'media',
        'seo',
        'forms',
        'bundle',
    ];

    /** @var list<string> */
    private const array CORE_MODULE_PACKAGES = [
        'identity',
        'trust',
        'setup',
        'system',
        'extensions',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_SAAS_TENANCY = [
        'flexcms/tenancy',
        'axiomasoft/tenant-laravel',
        'axiomasoft/tenant-panels',
        'axiomasoft/tenant-postgres',
        'firebase/php-jwt',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_DEV_PACKAGES = [
        'phpunit/phpunit',
        'phpstan/phpstan',
        'phpstan/phpstan-strict-rules',
        'larastan/larastan',
        'rector/rector',
        'laravel/pint',
        'axiomasoft/packman-devtools',
        'axiomasoft/packman-testkit',
        'brianium/paratest',
        'phpbench/phpbench',
        'shipmonk/composer-dependency-analyser',
    ];

    public static function run(string $repoRoot, string $workDir): void
    {
        $repoRoot = rtrim($repoRoot, '/');
        $workDir = rtrim($workDir, '/');
        if ($workDir === '' || $workDir[0] !== '/') {
            throw new RuntimeException('Output directory must be an absolute path.');
        }

        if (is_dir($workDir)) {
            throw new RuntimeException("Output directory already exists: {$workDir}");
        }
        mkdir($workDir.'/dist', 0755, true);
        mkdir($workDir.'/editions', 0755, true);

        // 1. Build deterministic offline dist repository from core/* and extra/vendors/*
        $dist = EditionDistBuilder::build($repoRoot, $workDir.'/dist');
        $expectedRepoSha = trim((string) file_get_contents($repoRoot.'/config/platform/repository.sha256'));
        if ($dist['repositorySha256'] !== $expectedRepoSha) {
            throw new RuntimeException("Offline dist repository SHA-256 drift: expected {$expectedRepoSha}, got {$dist['repositorySha256']}");
        }
        $expectedOrigins = self::readJson($repoRoot.'/config/platform/origins.json');
        if ($dist['origins'] !== $expectedOrigins) {
            throw new RuntimeException('Offline dist origins.json drift against config/platform/origins.json');
        }

        // 2. Verify read-only themeply provenance
        /** @var array<string, mixed> $themeMeta */
        $themeMeta = self::readJson($repoRoot.'/config/platform/theme.json');
        $themeDir = $repoRoot.'/extra/vendors/themeply';
        $themeEntry = self::requireString($themeMeta['entry'] ?? null, 'theme.entry');
        $themeCssBytes = file_get_contents($themeDir.'/'.$themeEntry);
        $themeLockBytes = file_get_contents($themeDir.'/pnpm-lock.yaml');
        if ($themeCssBytes === false || $themeLockBytes === false) {
            throw new RuntimeException('Missing read-only themeply assets in extra/vendors/themeply.');
        }
        if (hash('sha256', $themeCssBytes) !== self::requireString($themeMeta['sha256'] ?? null, 'theme.sha256')) {
            throw new RuntimeException('Themeply CSS SHA-256 mismatch.');
        }
        if (hash('sha256', $themeLockBytes) !== self::requireString($themeMeta['lock'] ?? null, 'theme.lock')) {
            throw new RuntimeException('Themeply pnpm-lock.yaml SHA-256 mismatch.');
        }
        $themeLicense = (string) file_get_contents($themeDir.'/LICENSE');
        $locks = self::readJson($repoRoot.'/config/platform/locks.json');
        /** @var array<string, mixed> $providersMap */
        $providersMap = self::readJson($repoRoot.'/config/platform/providers.json');
        $writers = self::readJson($repoRoot.'/config/platform/writers.json');
        $workspace = self::readJson($repoRoot.'/config/platform/workspace.json');
        /** @var array<string, mixed> $themeon */
        $themeon = is_array($workspace['themeon'] ?? null) ? $workspace['themeon'] : [];
        $themeonCommit = is_string($themeon['commit'] ?? null) ? $themeon['commit'] : '';

        foreach (self::EDITIONS as $edition) {
            self::buildEdition(
                repoRoot: $repoRoot,
                workDir: $workDir,
                edition: $edition,
                distOrigins: $dist['origins'],
                expectedLockSha: self::requireString($locks[$edition] ?? null, "locks.{$edition}"),
                providersMap: $providersMap,
                writers: $writers,
                themeMeta: $themeMeta,
                themeCssBytes: $themeCssBytes,
                themeLicense: $themeLicense,
                themeonCommit: $themeonCommit,
            );
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $distOrigins
     * @param  array<string, mixed>  $providersMap
     * @param  array<int|string, mixed>  $writers
     * @param  array<string, mixed>  $themeMeta
     */
    private static function buildEdition(
        string $repoRoot,
        string $workDir,
        string $edition,
        array $distOrigins,
        string $expectedLockSha,
        array $providersMap,
        array $writers,
        array $themeMeta,
        string $themeCssBytes,
        string $themeLicense,
        string $themeonCommit,
    ): void {
        $srcEditionDir = $repoRoot.'/editions/'.$edition;
        $editionMeta = self::readJson($srcEditionDir.'/edition.json');
        $lockBytesCanonical = file_get_contents($srcEditionDir.'/composer.lock');
        $composerBytesCanonical = file_get_contents($srcEditionDir.'/composer.json');
        if ($lockBytesCanonical === false || $composerBytesCanonical === false) {
            throw new RuntimeException("Missing composer.json or composer.lock for edition {$edition}");
        }
        $actualLockSha = hash('sha256', $lockBytesCanonical);
        if ($actualLockSha !== $expectedLockSha) {
            throw new RuntimeException("Lockfile SHA-256 drift for {$edition}: expected {$expectedLockSha}, got {$actualLockSha}");
        }

        // Validate canonical edition schema and lockfile content-hash (offline; exact pins are required by policy).
        self::runCmd(['composer', 'validate', '--no-plugins', '--no-check-publish'], $srcEditionDir);

        $appDir = $workDir.'/'.$edition;
        mkdir($appDir, 0755, true);

        // Temporarily rewrite file:///dist -> file://$workDir/dist for non-root offline install
        $distUrl = 'file://'.$workDir.'/dist';
        file_put_contents($appDir.'/composer.json', str_replace('file:///dist', $distUrl, $composerBytesCanonical));
        file_put_contents($appDir.'/composer.lock', str_replace('file:///dist/', $distUrl.'/', $lockBytesCanonical));
        file_put_contents($appDir.'/edition.json', (string) file_get_contents($srcEditionDir.'/edition.json'));

        self::runCmd([
            'composer',
            'install',
            '--prefer-dist',
            '--no-dev',
            '--no-plugins',
            '--no-scripts',
            '--no-progress',
            '--no-interaction',
        ], $appDir);
        self::runCmd(['composer', 'check-platform-reqs', '--no-dev'], $appDir);

        // Restore canonical manifests and normalize installed metadata so artifact is path-independent
        file_put_contents($appDir.'/composer.json', $composerBytesCanonical);
        file_put_contents($appDir.'/composer.lock', $lockBytesCanonical);
        self::normalizeInstalledMetadata($appDir, $distUrl);

        $installed = self::readJson($appDir.'/vendor/composer/installed.json');
        if (($installed['dev'] ?? true) !== false) {
            throw new RuntimeException("Production artifact {$edition} must have dev=false in installed.json");
        }
        $devNames = $installed['dev-package-names'] ?? [];
        if (is_array($devNames) && $devNames !== []) {
            throw new RuntimeException("Production artifact {$edition} must have empty dev-package-names.");
        }

        /** @var list<mixed> $installedPackages */
        $installedPackages = is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
        $installedNames = [];
        foreach ($installedPackages as $pkg) {
            if (! is_array($pkg) || ! is_string($pkg['name'] ?? null)) {
                continue;
            }
            $name = $pkg['name'];
            $installedNames[] = $name;
            if (in_array($name, self::FORBIDDEN_DEV_PACKAGES, true)) {
                throw new RuntimeException("Dev package leaked into {$edition}: {$name}");
            }
            if (preg_match('~^(?:flexcms|axiomasoft)/~', $name) === 1) {
                $sha = $distOrigins[$name]['sha256'] ?? null;
                if (! is_string($sha)) {
                    throw new RuntimeException("Unknown local origin for {$name} in {$edition}");
                }
                self::verifyInstalledAgainstZip($appDir.'/vendor/'.$name, $workDir.'/dist/'.$sha.'.zip', $name);
            }
        }
        self::assertEditionPackages($edition, $installedNames);

        // Copy first-party runtime trees (strictly excluding examples/*, tests/, Fixtures/, symlinks)
        $copyDirs = ['app', 'bootstrap', 'config', 'database', 'lang'];
        foreach ($copyDirs as $dir) {
            if (is_dir($repoRoot.'/'.$dir)) {
                self::copyTree($repoRoot.'/'.$dir, $appDir.'/'.$dir);
            }
        }
        copy($repoRoot.'/artisan', $appDir.'/artisan');
        chmod($appDir.'/artisan', 0755);
        self::copyTree($repoRoot.'/bootstrapper/src', $appDir.'/bootstrapper/src');

        foreach (self::BASE_PACKAGES as $pkg) {
            self::copyPackage($repoRoot.'/packages/'.$pkg, $appDir.'/packages/'.$pkg);
        }
        foreach (self::CORE_MODULE_PACKAGES as $pkg) {
            self::copyPackage($repoRoot.'/core/'.$pkg, $appDir.'/core/'.$pkg);
        }
        if (is_dir($repoRoot.'/themes')) {
            self::copyTree($repoRoot.'/themes', $appDir.'/themes');
        }

        // Write deterministic local autoloader & boot plan
        LocalAutoload::write($appDir);

        $activeProviders = [];
        $activeModules = [];
        foreach ($installedPackages as $pkg) {
            if (! is_array($pkg)) {
                continue;
            }
            $name = is_string($pkg['name'] ?? null) ? $pkg['name'] : '';
            $extra = is_array($pkg['extra'] ?? null) ? $pkg['extra'] : [];
            $laravel = is_array($extra['laravel'] ?? null) ? $extra['laravel'] : [];
            $declared = is_array($laravel['providers'] ?? null) ? $laravel['providers'] : [];
            if ($declared !== [] && isset($providersMap[$name])) {
                $activeProviders[$name] = $providersMap[$name];
            }
            $packman = is_array($extra['packman'] ?? null) ? $extra['packman'] : [];
            if (is_string($packman['module'] ?? null)) {
                $activeModules[$name] = $packman['module'];
            }
        }
        ksort($activeProviders, SORT_STRING);
        ksort($activeModules, SORT_STRING);

        $editionWriters = [];
        foreach ($writers as $row) {
            if (! is_array($row) || count($row) < 3 || ! is_array($row[2])) {
                continue;
            }
            if (in_array($edition, $row[2], true)) {
                $editionWriters[(string) $row[0]] = (string) $row[1];
            }
        }
        ksort($editionWriters, SORT_STRING);

        $plan = [
            'edition' => $edition,
            'profile' => $edition,
            'lock' => $actualLockSha,
            'providers' => array_values($activeProviders),
            'modules' => $activeModules,
            'writers' => $editionWriters,
            'packages' => is_array($editionMeta['packages'] ?? null) ? array_values($editionMeta['packages']) : [],
            'schemaSets' => is_array($editionMeta['schemaSets'] ?? null) ? array_values($editionMeta['schemaSets']) : [],
            'schemaMap' => is_string($schemaMapSha = hash_file('sha256', $appDir.'/config/platform/schema-map.json')) ? $schemaMapSha : '',
        ];
        file_put_contents(
            $appDir.'/bootstrap/plan.json',
            json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        // Emit deterministic theme CSS (0 JS) and themeply license
        if (! is_dir($appDir.'/public')) {
            mkdir($appDir.'/public', 0755, true);
        }
        copy($repoRoot.'/public/index.php', $appDir.'/public/index.php');
        chmod($appDir.'/public/index.php', 0644);
        $variants = is_array($themeMeta['variants'] ?? null) ? $themeMeta['variants'] : [];
        $accent = self::requireString($variants[$edition] ?? null, "theme.variants.{$edition}");
        $css = $themeCssBytes."\n:root{--accent:{$accent}}\n";
        $cssSha = hash('sha256', $css);
        $cssFile = 'theme-'.$cssSha.'.css';
        file_put_contents($appDir.'/public/'.$cssFile, $css);
        file_put_contents($appDir.'/public/LICENSE.themeply', $themeLicense);

        // Purge any host-copied compiled caches before building the edition's own registries
        foreach (['modules.php', 'flex-modules.php', 'config.php', 'packages.php', 'services.php'] as $cacheFile) {
            $cachePath = $appDir.'/bootstrap/cache/'.$cacheFile;
            if (is_file($cachePath)) {
                unlink($cachePath);
            }
        }
        $routeCaches = glob($appDir.'/bootstrap/cache/routes-*.php');
        foreach ($routeCaches !== false ? $routeCaches : [] as $routeCacheFile) {
            unlink($routeCacheFile);
        }

        // Compile Packman module registry and immutable block release against pinned read-only themeply
        self::runCmd([PHP_BINARY, $appDir.'/artisan', 'modules:compile'], $appDir, ['APP_ENV' => 'testing']);
        $releaseEnv = getenv('FLEXCMS_RELEASE_ID');
        $blockReleaseId = (is_string($releaseEnv) && $releaseEnv !== '') ? $releaseEnv : 'r1';
        self::runCmd(
            [PHP_BINARY, $appDir.'/artisan', 'flex:blocks:compile', $blockReleaseId, '--json'],
            $appDir,
            [
                'FLEXCMS_RENDER_PROFILE' => $edition,
                'FLEXCMS_THEMES_PATH' => $appDir.'/themes',
                'FLEXCMS_THEMES' => 'agency,showcase',
                'FLEXCMS_THEMEPLY_PATH' => $repoRoot.'/extra/vendors/themeply/packages/css',
                'FLEXCMS_THEMEPLY_SHA256' => self::requireString($themeMeta['sha256'] ?? null, 'theme.sha256'),
                'FLEXCMS_THEMEPLY_COMMIT' => $themeonCommit,
                'FLEXCMS_THEMEPLY_LOCK' => self::requireString($themeMeta['lock'] ?? null, 'theme.lock'),
            ],
        );

        // Collect all files and enforce strict isolation invariants
        $files = self::collectArtifactFiles($appDir, $edition);
        $treeJson = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $treeHash = hash('sha256', $treeJson);

        $outDir = $workDir.'/editions/'.$edition.'/'.$treeHash;
        mkdir($outDir, 0755, true);

        $inventory = ['migrations' => [], 'Models' => [], 'Jobs' => [], 'Events' => []];
        foreach (array_keys($files) as $relPath) {
            if (! str_ends_with($relPath, '.php')) {
                continue;
            }
            $parts = explode('/', $relPath);
            foreach (array_keys($inventory) as $kind) {
                if (in_array($kind, $parts, true)) {
                    $inventory[$kind][] = $relPath;
                }
            }
        }

        // Generate SBOM, license-exceptions, dependency graph
        $lockData = json_decode($lockBytesCanonical, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array<string, mixed>> $lockPackages */
        $lockPackages = is_array($lockData) && is_array($lockData['packages'] ?? null) ? $lockData['packages'] : [];
        $sbom = [];
        $exceptions = [];
        $graph = [];
        foreach ($lockPackages as $p) {
            $name = is_string($p['name'] ?? null) ? $p['name'] : '';
            $licenses = is_array($p['license'] ?? null) ? array_values($p['license']) : [];
            if ($licenses === []) {
                throw new RuntimeException("Missing license metadata for {$name}");
            }
            if ($licenses !== ['MIT']) {
                $exceptions[$name] = $licenses;
            }
            $graph[$name] = is_array($p['require'] ?? null) ? $p['require'] : [];
            $prefix = 'vendor/'.$name.'/';
            $installedBytes = 0;
            foreach ($files as $relPath => $meta) {
                if (str_starts_with($relPath, $prefix)) {
                    $installedBytes += $meta['bytes'];
                }
            }
            $sbom[$name] = [
                'version' => is_string($p['version'] ?? null) ? $p['version'] : '',
                'licenses' => $licenses,
                'origin' => $distOrigins[$name] ?? ($p['source'] ?? null),
                'dist' => $p['dist'] ?? null,
                'installedBytes' => $installedBytes,
            ];
        }
        ksort($sbom, SORT_STRING);
        ksort($exceptions, SORT_STRING);
        ksort($graph, SORT_STRING);

        $assets = $themeMeta;
        $assets['entry'] = $cssFile;
        $assets['sha256'] = $cssSha;
        $assets['sourceSha256'] = $themeMeta['sha256'] ?? '';
        $assets['commit'] = $themeonCommit;
        $assets['javascript'] = [];

        self::writeSortedJson($outDir.'/sbom.json', $sbom);
        self::writeSortedJson($outDir.'/license-exceptions.json', $exceptions);
        self::writeSortedJson($outDir.'/graph.json', $graph);
        self::writeSortedJson($outDir.'/tree.json', $files);
        self::writeSortedJson($outDir.'/inventory.json', $inventory);
        self::writeSortedJson($outDir.'/assets.json', $assets);
        copy($appDir.'/edition.json', $outDir.'/edition.json');
        copy($appDir.'/bootstrap/plan.json', $outDir.'/plan.json');
        copy($appDir.'/composer.json', $outDir.'/composer.json');
        copy($appDir.'/composer.lock', $outDir.'/composer.lock');

        // Build bit-for-bit deterministic application.zip
        $archivePath = $outDir.'/application.zip';
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException("Unable to create {$archivePath}");
        }
        foreach ($files as $relPath => $meta) {
            $absPath = $appDir.'/'.$relPath;
            $bytes = file_get_contents($absPath);
            if ($bytes === false || hash('sha256', $bytes) !== $meta['sha256']) {
                $zip->close();
                throw new RuntimeException("File drift while archiving {$relPath}");
            }
            if (! $zip->addFromString($relPath, $bytes)) {
                $zip->close();
                throw new RuntimeException("Failed adding {$relPath} to application.zip");
            }
            $zip->setMtimeName($relPath, EditionDistBuilder::FIXED_MTIME);
            $mode = ($relPath === 'artisan' || str_starts_with($relPath, 'vendor/bin/')) ? 0100755 : 0100644;
            $zip->setExternalAttributesName($relPath, ZipArchive::OPSYS_UNIX, $mode << 16);
            $zip->setCompressionName($relPath, ZipArchive::CM_DEFLATE);
        }
        $zip->close();

        $artifacts = [];
        $outEntries = scandir($outDir);
        foreach ($outEntries !== false ? $outEntries : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $outDir.'/'.$entry;
            if (is_file($full)) {
                $sha = hash_file('sha256', $full);
                if (is_string($sha)) {
                    $artifacts[$entry] = $sha;
                }
            }
        }
        ksort($artifacts, SORT_STRING);

        self::writeSortedJson($outDir.'/manifest.json', [
            'edition' => $edition,
            'profile' => $edition,
            'tree' => $treeHash,
            'lock' => $actualLockSha,
            'files' => count($files),
            'artifacts' => $artifacts,
        ]);

        echo sprintf("Built editions/%s: tree=%s files=%d sbom=%d\n", $edition, $treeHash, count($files), count($sbom));
    }

    /** @param list<string> $installedNames */
    private static function assertEditionPackages(string $edition, array $installedNames): void
    {
        $map = array_fill_keys($installedNames, true);
        foreach (self::FORBIDDEN_SAAS_TENANCY as $forbidden) {
            if (isset($map[$forbidden])) {
                throw new RuntimeException("Forbidden SaaS tenancy package '{$forbidden}' in {$edition}");
            }
        }
        if ($edition === 'cms' || $edition === 'agency') {
            foreach ($installedNames as $name) {
                if (str_starts_with($name, 'axiomasoft/') && preg_match('~^axiomasoft/(?:azguard|packman|tenant|vaulter)(?:-|$)~', $name) !== 1) {
                    throw new RuntimeException("Unexpected vendor package '{$name}' in {$edition}");
                }
                if (str_starts_with($name, 'examples/')) {
                    throw new RuntimeException("Unexpected example package '{$name}' in {$edition}");
                }
            }
            if ($edition === 'agency' && ! isset($map['symfony/yaml'])) {
                throw new RuntimeException('agency edition requires symfony/yaml.');
            }
        }
    }

    /** @return array<string, array{sha256: string, bytes: int}> */
    private static function collectArtifactFiles(string $appDir, string $edition): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($appDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isLink()) {
                throw new RuntimeException("Symlink forbidden in release artifact: {$item->getPathname()}");
            }
            if (! $item->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($appDir) + 1));
            if (str_starts_with($rel, 'examples/') || $rel === 'public/flex-setup.php') {
                throw new RuntimeException("Forbidden file in {$edition} artifact: {$rel}");
            }
            if ($edition === 'cms' || $edition === 'agency') {
                if (str_starts_with($rel, 'products/')) {
                    throw new RuntimeException("Cross-edition leakage in {$edition}: {$rel}");
                }
            }
            $sha = hash_file('sha256', $item->getPathname());
            if (! is_string($sha)) {
                throw new RuntimeException("Unreadable artifact file: {$rel}");
            }
            $size = $item->getSize();
            $files[$rel] = [
                'sha256' => $sha,
                'bytes' => $size !== false ? $size : 0,
            ];
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    private static function normalizeInstalledMetadata(string $appDir, string $distUrl): void
    {
        foreach (['vendor/composer/installed.json', 'vendor/composer/installed.php'] as $rel) {
            $path = $appDir.'/'.$rel;
            if (! is_file($path)) {
                continue;
            }
            $raw = file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            $normalized = str_replace($distUrl.'/', 'file:///dist/', $raw);
            // Also handle JSON-escaped slashes (file:\/\/\/...)
            $escapedDist = str_replace('/', '\\/', $distUrl);
            $normalized = str_replace($escapedDist.'\\/', 'file:\\/\\/\\/dist\\/', $normalized);
            file_put_contents($path, $normalized);
        }
    }

    private static function verifyInstalledAgainstZip(string $pkgDir, string $zipPath, string $name): void
    {
        if (! is_dir($pkgDir) || is_link($pkgDir)) {
            throw new RuntimeException("Invalid installed directory for {$name}");
        }
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException("Unable to open dist zip for {$name}: {$zipPath}");
        }
        $expected = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (is_string($entryName)) {
                $expected[substr($entryName, strlen('package/'))] = $i;
            }
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pkgDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($pkgDir) + 1));
            if ($item->isLink()) {
                $zip->close();
                throw new RuntimeException("Symlink in installed package {$name}/{$rel}");
            }
            if ($item->isDir()) {
                continue;
            }
            if (! isset($expected[$rel])) {
                $zip->close();
                throw new RuntimeException("Unexpected file in installed package {$name}/{$rel}");
            }
            $zipBytes = $zip->getFromIndex($expected[$rel]);
            $diskSha = hash_file('sha256', $item->getPathname());
            if ($zipBytes === false || $diskSha !== hash('sha256', $zipBytes)) {
                $zip->close();
                throw new RuntimeException("Installed file drift in {$name}/{$rel}");
            }
            unset($expected[$rel]);
        }
        $zip->close();
        if ($expected !== []) {
            $first = array_key_first($expected);
            throw new RuntimeException("Missing file in installed package {$name}/{$first}");
        }
    }

    private static function copyPackage(string $src, string $dst): void
    {
        if (! is_dir($src)) {
            throw new RuntimeException("Missing package directory: {$src}");
        }
        self::copyTree($src, $dst, excludeDirs: ['tests', 'Fixtures', 'node_modules']);
    }

    /** @param list<string> $excludeDirs */
    private static function copyTree(string $src, string $dst, array $excludeDirs = []): void
    {
        if (is_link($src)) {
            throw new RuntimeException("Refusing symlink: {$src}");
        }
        if (! is_dir($dst) && ! mkdir($dst, 0755, true) && ! is_dir($dst)) {
            throw new RuntimeException("Unable to create directory: {$dst}");
        }
        $it = new FilesystemIterator($src, FilesystemIterator::SKIP_DOTS);
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            $name = $item->getFilename();
            if ($item->isLink()) {
                throw new RuntimeException("Refusing symlink: {$item->getPathname()}");
            }
            if ($item->isDir()) {
                if (in_array($name, $excludeDirs, true)) {
                    continue;
                }
                self::copyTree($item->getPathname(), $dst.'/'.$name, $excludeDirs);
            } elseif ($item->isFile()) {
                copy($item->getPathname(), $dst.'/'.$name);
            }
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $extraEnv
     */
    private static function runCmd(array $command, string $cwd, array $extraEnv = []): void
    {
        $pathEnv = getenv('PATH');
        $composerHome = getenv('COMPOSER_HOME');
        $composerCache = getenv('COMPOSER_CACHE_DIR');
        $composerCacheFiles = getenv('COMPOSER_CACHE_FILES_DIR');
        $xdgCacheHome = getenv('XDG_CACHE_HOME');
        $homeEnv = getenv('HOME');
        $env = [
            'PATH' => ($pathEnv !== false && $pathEnv !== '') ? $pathEnv : '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_NO_AUDIT' => '1',
            'COMPOSER_HOME' => ($composerHome !== false && $composerHome !== '') ? $composerHome : '/tmp/composer-cache',
            'COMPOSER_CACHE_DIR' => ($composerCache !== false && $composerCache !== '') ? $composerCache : '/tmp/composer-cache',
            'HOME' => ($homeEnv !== false && $homeEnv !== '') ? $homeEnv : '/tmp',
        ];
        if ($composerCacheFiles !== false && $composerCacheFiles !== '') {
            $env['COMPOSER_CACHE_FILES_DIR'] = $composerCacheFiles;
        }
        if ($xdgCacheHome !== false && $xdgCacheHome !== '') {
            $env['XDG_CACHE_HOME'] = $xdgCacheHome;
        }
        foreach ($extraEnv as $key => $value) {
            $env[$key] = $value;
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to spawn command: '.implode(' ', $command));
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ($open !== []) {
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1);
            if ($ready === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && feof($stream))) {
                    $idx = array_search($stream, $open, true);
                    if ($idx !== false) {
                        unset($open[$idx]);
                    }

                    continue;
                }
                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        if ($exitCode !== 0) {
            throw new RuntimeException(
                'Command failed (exit '.$exitCode.'): '.implode(' ', $command)."\n".$stderr."\n".$stdout,
            );
        }
    }

    /** @return array<mixed> */
    private static function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Unreadable JSON file: {$path}");
        }
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException("Expected JSON object/array in {$path}");
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private static function writeSortedJson(string $path, array $data): void
    {
        $bytes = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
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

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $out = $argv[1] ?? '';
    if ($out === '') {
        fwrite(STDERR, "Usage: php tools/release/build-editions.php <absolute-output-dir>\n");
        exit(2);
    }
    BuildEditions::run(dirname(__DIR__, 2), $out);
}
