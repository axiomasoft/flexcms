<?php

declare(strict_types=1);

use FlexCMS\Content\ContentModule;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderModule;
use FlexCMS\Render\Themes\BuildTokens;
use FlexStore\Storefront\Blocks\OfferGrid\Definition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;

/**
 * Host CLI for compiling block definitions, theme layers, overrides, and Themeply CSS into a release bundle.
 *
 * Usage:
 *   php tools/release/compile-blocks.php --profile=cms --release=r2-cms [--out=/tmp/out] [--t01-root=/path/to/t01]
 */
$repoRoot = dirname(__DIR__, 2);
$opts = getopt('', [
    'profile:',
    'release:',
    'base-release::',
    'out::',
    'cache-file::',
    'source-root::',
    'themeply-dir::',
    't01-root::',
    't01-assets::',
    't01-handoff::',
    'previous-cache::',
    'previous-blade-dir::',
    'previous-assets-dir::',
    'previous-source-root::',
    'old-assets-required',
    'fixtures',
]);

$isFixtures = isset($opts['fixtures']);
$t01RootArg = isset($opts['t01-root']) && is_string($opts['t01-root']) ? rtrim($opts['t01-root'], '/') : null;
$t01AssetsPath = isset($opts['t01-assets']) && is_string($opts['t01-assets']) ? $opts['t01-assets'] : null;
$t01HandoffPath = isset($opts['t01-handoff']) && is_string($opts['t01-handoff']) ? $opts['t01-handoff'] : null;

if (! $isFixtures) {
    if (
        $t01RootArg === null || $t01RootArg === ''
        || $t01AssetsPath === null || $t01AssetsPath === ''
        || $t01HandoffPath === null || $t01HandoffPath === ''
    ) {
        fwrite(STDERR, "Production build requires --t01-root, --t01-assets, and --t01-handoff (pass --fixtures only for isolated fixture tests)\n");
        exit(3);
    }
    $t01Autoload = $t01RootArg.'/vendor/autoload.php';
    if (! is_file($t01Autoload)) {
        fwrite(STDERR, "Missing T01 vendor/autoload.php in {$t01RootArg}\n");
        exit(3);
    }
    $autoloadCandidates = [$t01Autoload];
} else {
    if ($t01RootArg !== null || $t01AssetsPath !== null || $t01HandoffPath !== null) {
        fwrite(STDERR, "--fixtures cannot be combined with --t01-root, --t01-assets, or --t01-handoff\n");
        exit(3);
    }
    $cwd = getcwd();
    $autoloadCandidates = array_values(array_filter([
        $cwd !== false ? $cwd.'/vendor/autoload.php' : null,
        '/app/vendor/autoload.php',
        $repoRoot.'/vendor/autoload.php',
    ]));
}

$loadedVendor = false;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $loadedVendor = true;
        break;
    }
}

if (! $loadedVendor) {
    fwrite(STDERR, "Unable to locate vendor/autoload.php\n");
    exit(1);
}

$cwdForAutoload = getcwd();
if ($cwdForAutoload !== false && is_file($cwdForAutoload.'/bootstrap/local-autoload.php')) {
    require_once $cwdForAutoload.'/bootstrap/local-autoload.php';
}
if (! class_exists(CompileBlocks::class)) {
    require_once $repoRoot.'/tools/release/LocalAutoload.php';
    LocalAutoload::register($repoRoot);
}

$envProfile = getenv('PROFILE');
$profile = isset($opts['profile']) && is_string($opts['profile'])
    ? $opts['profile']
    : (is_string($envProfile) && $envProfile !== '' ? $envProfile : 'cms');
if (! in_array($profile, ['cms', 'store', 'studio'], true)) {
    fwrite(STDERR, "Unsupported --profile={$profile}\n");
    exit(2);
}

$releaseId = isset($opts['release']) && is_string($opts['release']) ? $opts['release'] : '';
if ($releaseId === '') {
    fwrite(STDERR, "Missing required --release=<releaseId>\n");
    exit(2);
}

$sourceRoot = isset($opts['source-root']) && is_string($opts['source-root']) ? rtrim($opts['source-root'], '/') : $repoRoot;
if (! is_dir($sourceRoot)) {
    fwrite(STDERR, "Invalid --source-root={$sourceRoot}\n");
    exit(2);
}

$baseRelease = isset($opts['base-release']) && is_string($opts['base-release']) ? $opts['base-release'] : 'b1';
$currentDir = getcwd();
$defaultOut = ($currentDir !== false && $currentDir !== $repoRoot && is_writable($currentDir))
    ? $currentDir
    : sys_get_temp_dir().'/flexcms-render-'.$profile.'-'.$releaseId;
$outDir = isset($opts['out']) && is_string($opts['out']) ? rtrim($opts['out'], '/') : $defaultOut;
$cacheFile = isset($opts['cache-file']) && is_string($opts['cache-file'])
    ? $opts['cache-file']
    : ($outDir.'/bootstrap/cache/flex-blocks.php');

$themeJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/theme.json'), true, flags: JSON_THROW_ON_ERROR);
$workspaceJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
$locksJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/locks.json'), true, flags: JSON_THROW_ON_ERROR);
$writersJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/writers.json'), true, flags: JSON_THROW_ON_ERROR);
if (! is_array($themeJson) || ! is_array($workspaceJson) || ! is_array($locksJson) || ! is_array($writersJson)) {
    fwrite(STDERR, "Invalid profile metadata JSON\n");
    exit(3);
}
$themeVariants = is_array($themeJson['variants'] ?? null) ? $themeJson['variants'] : [];
$themeon = is_array($workspaceJson['themeon'] ?? null) ? $workspaceJson['themeon'] : [];

$t01Verified = null;
$t01Root = $t01RootArg;

if ($isFixtures) {
    $envThemeDir = getenv('THEMEPLY_CSS_DIR');
    $themeplyDir = isset($opts['themeply-dir']) && is_string($opts['themeply-dir'])
        ? rtrim($opts['themeply-dir'], '/')
        : (is_string($envThemeDir) && $envThemeDir !== '' ? $envThemeDir : ($repoRoot.'/tests/Fixtures/themeply/packages/css'));
} else {
    if ($t01Root === null || ! is_dir($t01Root)) {
        fwrite(STDERR, 'Missing T01 root directory: '.($t01Root ?? '')."\n");
        exit(3);
    }

    $planFile = is_file($t01Root.'/bootstrap/plan.json')
        ? ($t01Root.'/bootstrap/plan.json')
        : ($t01Root.'/plan.json');
    if (! is_file($planFile)) {
        fwrite(STDERR, "Missing T01 bootstrap/plan.json in {$t01Root}\n");
        exit(3);
    }
    $plan = json_decode((string) file_get_contents($planFile), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($plan) || ($plan['profile'] ?? null) !== $profile) {
        $got = is_array($plan) && is_scalar($plan['profile'] ?? null) ? (string) $plan['profile'] : 'null';
        fwrite(STDERR, "T01 plan profile mismatch: expected {$profile}, got {$got}\n");
        exit(3);
    }

    $t01LockFile = $t01Root.'/composer.lock';
    $editionDir = $profile === 'studio' ? 'agency' : $profile;
    $profileLockFile = $repoRoot."/editions/{$editionDir}/composer.lock";
    if (! is_file($t01LockFile) || ! is_file($profileLockFile)) {
        fwrite(STDERR, "Missing composer.lock for T01 lock verification in {$t01Root}\n");
        exit(3);
    }
    $actualT01Lock = (string) hash_file('sha256', $t01LockFile);
    $expectedProfileLock = (string) hash_file('sha256', $profileLockFile);
    $declaredLock = is_string($plan['lock'] ?? null) ? $plan['lock'] : '';
    $expectedLockPin = $locksJson[$profile] ?? null;
    if (
        ! is_string($expectedLockPin)
        || ! hash_equals($expectedLockPin, $expectedProfileLock)
        || ! hash_equals($expectedProfileLock, $actualT01Lock)
        || ! hash_equals($actualT01Lock, $declaredLock)
    ) {
        fwrite(STDERR, "T01 lock verification failed for profile {$profile}\n");
        exit(3);
    }

    $planModules = is_array($plan['modules'] ?? null) ? $plan['modules'] : [];
    if (! isset($planModules['corex/media'])) {
        fwrite(STDERR, "T01 plan missing corex/media\n");
        exit(3);
    }
    $planWriters = is_array($plan['writers'] ?? null) ? $plan['writers'] : [];
    foreach ($writersJson as $writerRow) {
        if (! is_array($writerRow) || ! is_string($writerRow[0] ?? null) || ! is_string($writerRow[1] ?? null) || ! is_array($writerRow[2] ?? null)) {
            continue;
        }
        [$writerKey, $writerOwner, $writerProfiles] = $writerRow;
        if (in_array($profile, $writerProfiles, true) && (($planWriters[$writerKey] ?? null) !== $writerOwner)) {
            fwrite(STDERR, "T01 plan writer mismatch for {$writerKey}: expected {$writerOwner}\n");
            exit(3);
        }
    }

    $installedJson = $t01Root.'/vendor/composer/installed.json';
    if (! is_file($installedJson)) {
        fwrite(STDERR, "Missing T01 vendor/composer/installed.json in {$t01Root}\n");
        exit(3);
    }
    $installed = json_decode((string) file_get_contents($installedJson), true, flags: JSON_THROW_ON_ERROR);
    $installedPkgs = is_array($installed) && is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
    $installedNames = array_column($installedPkgs, 'name');
    if (! in_array('packman/modules', $installedNames, true)) {
        fwrite(STDERR, "T01 vendor missing packman/modules\n");
        exit(3);
    }
    if ($profile !== 'store') {
        foreach ($installedNames as $pkgName) {
            if (is_string($pkgName) && str_starts_with($pkgName, 'commerz/core')) {
                fwrite(STDERR, "Forbidden commerce package {$pkgName} in profile {$profile}\n");
                exit(3);
            }
        }
    }

    if ($t01HandoffPath === null || ! is_file($t01HandoffPath)) {
        fwrite(STDERR, 'Missing T01 handoff receipt at '.($t01HandoffPath ?? '')."\n");
        exit(3);
    }
    $handoff = json_decode((string) file_get_contents($t01HandoffPath), true, flags: JSON_THROW_ON_ERROR);
    $handoffProfiles = is_array($handoff) && is_array($handoff['config/platform'] ?? null) ? $handoff['config/platform'] : [];
    $handoffProfile = is_array($handoffProfiles[$profile] ?? null) ? $handoffProfiles[$profile] : null;
    if (
        $handoffProfile === null
        || ! is_string($handoffProfile['lock'] ?? null)
        || ! is_string($handoffProfile['plan'] ?? null)
        || ! hash_equals($declaredLock, $handoffProfile['lock'])
        || ! hash_equals((string) hash_file('sha256', $planFile), $handoffProfile['plan'])
    ) {
        fwrite(STDERR, "T01 handoff receipt mismatch for profile {$profile}\n");
        exit(3);
    }

    if ($t01AssetsPath === null || ! is_file($t01AssetsPath)) {
        fwrite(STDERR, 'Missing T01 assets.json at '.($t01AssetsPath ?? '')."\n");
        exit(3);
    }
    $t01Assets = json_decode((string) file_get_contents($t01AssetsPath), true, flags: JSON_THROW_ON_ERROR);
    if (
        ! is_array($t01Assets)
        || ($t01Assets['commit'] ?? null) !== ($themeon['commit'] ?? null)
        || ($t01Assets['lock'] ?? null) !== ($themeJson['lock'] ?? null)
        || ($t01Assets['sourceSha256'] ?? null) !== ($themeJson['sha256'] ?? null)
    ) {
        fwrite(STDERR, "T01 assets.json provenance mismatch\n");
        exit(3);
    }
    $expectedAccent = is_string($themeVariants[$profile] ?? null) ? $themeVariants[$profile] : null;
    if ($expectedAccent === null || ($t01Assets['variants'][$profile] ?? null) !== $expectedAccent) {
        fwrite(STDERR, "T01 assets.json accent mismatch for {$profile}\n");
        exit(3);
    }
    if (! isset($t01Assets['entry']) || ! is_string($t01Assets['entry'])) {
        fwrite(STDERR, "T01 assets.json missing entry CSS\n");
        exit(3);
    }
    $entryCssFile = $t01Root.'/public/'.$t01Assets['entry'];
    if (! is_file($entryCssFile) || ! is_string($t01Assets['sha256'] ?? null) || ! hash_equals($t01Assets['sha256'], (string) hash_file('sha256', $entryCssFile))) {
        fwrite(STDERR, "T01 public entry CSS mismatch: {$entryCssFile}\n");
        exit(3);
    }
    $entryCssBody = (string) file_get_contents($entryCssFile);
    if (! str_contains($entryCssBody, ":root{--accent:{$expectedAccent}}")) {
        fwrite(STDERR, "T01 public entry CSS missing profile accent {$expectedAccent}\n");
        exit(3);
    }

    $envThemeDir = getenv('THEMEPLY_CSS_DIR');
    $themeplyDir = isset($opts['themeply-dir']) && is_string($opts['themeply-dir'])
        ? rtrim($opts['themeply-dir'], '/')
        : (is_string($envThemeDir) && $envThemeDir !== '' ? $envThemeDir : (is_dir('/theme/packages/css') ? '/theme/packages/css' : ''));
    if ($themeplyDir === '' || ! is_dir($themeplyDir)) {
        fwrite(STDERR, "Production build requires verified Themeply CSS directory (--themeply-dir or THEMEPLY_CSS_DIR)\n");
        exit(3);
    }

    $t01Verified = [
        'planProfile' => $plan['profile'],
        'planLock' => $declaredLock,
        'writers' => $planWriters,
        'entryCss' => $t01Assets['entry'],
        'entryCssSha256' => $t01Assets['sha256'],
        'accent' => $expectedAccent,
    ];
}

$previousRegistry = null;
if (isset($opts['previous-cache']) && is_string($opts['previous-cache'])) {
    $prevCache = $opts['previous-cache'];
    $prevBladeDir = isset($opts['previous-blade-dir']) && is_string($opts['previous-blade-dir']) ? $opts['previous-blade-dir'] : ($outDir.'/storage/framework/views');
    $prevAssetsDir = isset($opts['previous-assets-dir']) && is_string($opts['previous-assets-dir']) ? $opts['previous-assets-dir'] : ($outDir.'/public/assets');
    $prevSourceRoot = isset($opts['previous-source-root']) && is_string($opts['previous-source-root']) ? rtrim($opts['previous-source-root'], '/') : $sourceRoot;
    $prevRootMap = [
        'pkg:flexcms/content' => $prevSourceRoot.'/packages/content',
        ...($profile === 'store' ? ['pkg:flexstore/storefront' => $prevSourceRoot.'/packages/storefront'] : []),
        'pkg:studio/pickup' => $prevSourceRoot.'/packages/studio-pickup',
        'theme:agency' => $prevSourceRoot.'/themes/agency',
        'theme:showcase' => $prevSourceRoot.'/themes/showcase',
        'project:s1' => $prevSourceRoot.'/projects/s1',
    ];
    try {
        $previousRegistry = BlockRegistry::fromCacheFile($prevCache, $prevRootMap, $prevBladeDir, $prevAssetsDir);
    } catch (DomainException|RuntimeException $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(4);
    }
}

$textMediaDefFile = $sourceRoot.'/packages/content/blocks/TextMedia/Definition.php';
$pickupDefFile = $sourceRoot.'/packages/studio-pickup/blocks/PickupPoints/Definition.php';
if (! is_file($textMediaDefFile) || ! is_file($pickupDefFile)) {
    fwrite(STDERR, "Missing host block definitions under source root {$sourceRoot}\n");
    exit(2);
}
require_once $textMediaDefFile;
require_once $pickupDefFile;

$renderModule = (new RenderModule)->manifest();
$sources = [
    new BlockPackageSource(
        (new ContentModule)->manifest(),
        $sourceRoot.'/packages/content',
        'FlexCMS\\Content\\Blocks\\',
    ),
    new BlockPackageSource(
        ModuleManifest::make('studio/pickup')->title('Studio Pickup')->components([PickupDefinition::class]),
        $sourceRoot.'/packages/studio-pickup',
        'Studio\\Pickup\\Blocks\\',
    ),
];

if ($profile === 'store') {
    require_once $sourceRoot.'/packages/storefront/blocks/OfferGrid/Definition.php';
    $sources[] = new BlockPackageSource(
        ModuleManifest::make('flexstore/storefront')->components([Definition::class]),
        $sourceRoot.'/packages/storefront', 'FlexStore\\Storefront\\Blocks\\',
    );
}

$includeStudioProjects = ($profile === 'studio') && ($releaseId !== 'b1');

$inputs = new ReleaseInputs(
    releaseId: $releaseId,
    baseRelease: $baseRelease,
    profile: $profile,
    sources: $sources,
    themes: [$sourceRoot.'/themes/agency', $sourceRoot.'/themes/showcase'],
    projects: $includeStudioProjects ? ['s1' => $sourceRoot.'/projects/s1'] : [],
    allowedRoots: [
        $sourceRoot.'/packages/content',
        $sourceRoot.'/packages/studio-pickup',
        ...($profile === 'store' ? [$sourceRoot.'/packages/storefront'] : []),
        $sourceRoot.'/themes',
        $sourceRoot.'/projects',
    ],
    cacheFile: $cacheFile,
    bladeCacheDir: $outDir.'/storage/framework/views',
    publicAssetsDir: $outDir.'/public/assets',
    themeply: [
        'commit' => $workspaceJson['themeon']['commit'],
        'lock' => $themeJson['lock'],
        'export' => './reset.css',
        'sourceSha256' => $themeJson['sha256'],
        'packageJsonPath' => $themeplyDir.'/package.json',
        'distDir' => $themeplyDir.'/dist',
        'variants' => $themeJson['variants'],
    ],
    previousRegistry: $previousRegistry,
    oldAssetsRequired: isset($opts['old-assets-required']),
);

try {
    (new BuildTokens)->verify($inputs->themes, $inputs->allowedRoots);
    $compilePolicy = new BlockCompilePolicy(
        $profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'],
    );
    $registry = (new CompileBlocks(policy: $compilePolicy))->handle($inputs);
} catch (DomainException|RuntimeException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(4);
}

$themeCssHashes = [];
foreach ($registry->assets->themeAssets as $themeKey => $entry) {
    $themeCssHashes[$themeKey] = [
        'sha256' => $entry['sha256'],
        'bytes' => $entry['bytes'],
        'publicPath' => $entry['publicPath'],
    ];
}

echo json_encode([
    'renderModule' => $renderModule->composerName,
    'releaseId' => $registry->releaseId,
    'baseRelease' => $registry->baseRelease,
    'profile' => $registry->profile,
    'mode' => $isFixtures ? 'fixtures' : 'production',
    'accent' => $themeJson['variants'][$profile],
    'checksum' => $registry->checksum,
    'cacheFile' => $inputs->cacheFile,
    'manifestPath' => $registry->assets->manifestFilePath(),
    'blocks' => array_keys($registry->blocks),
    'themes' => array_keys($registry->themes),
    'themeCss' => $themeCssHashes,
    'javascript' => $registry->assets->manifest['javascript'],
    't01Verified' => $t01Verified,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
