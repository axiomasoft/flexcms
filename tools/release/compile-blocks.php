<?php

declare(strict_types=1);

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
$t01RootArg = isset($opts['t01-root']) ? rtrim((string) $opts['t01-root'], '/') : null;
$t01AssetsPath = isset($opts['t01-assets']) ? (string) $opts['t01-assets'] : null;
$t01HandoffPath = isset($opts['t01-handoff']) ? (string) $opts['t01-handoff'] : null;

if (!$isFixtures) {
    if (
        $t01RootArg === null || $t01RootArg === ''
        || $t01AssetsPath === null || $t01AssetsPath === ''
        || $t01HandoffPath === null || $t01HandoffPath === ''
    ) {
        fwrite(STDERR, "Production build requires --t01-root, --t01-assets, and --t01-handoff (pass --fixtures only for isolated fixture tests)\n");
        exit(3);
    }
    $t01Autoload = $t01RootArg . '/vendor/autoload.php';
    if (!is_file($t01Autoload)) {
        fwrite(STDERR, "Missing T01 vendor/autoload.php in {$t01RootArg}\n");
        exit(3);
    }
    $autoloadCandidates = [$t01Autoload];
} else {
    if ($t01RootArg !== null || $t01AssetsPath !== null || $t01HandoffPath !== null) {
        fwrite(STDERR, "--fixtures cannot be combined with --t01-root, --t01-assets, or --t01-handoff\n");
        exit(3);
    }
    $autoloadCandidates = array_values(array_filter([
        getcwd() . '/vendor/autoload.php',
        '/app/vendor/autoload.php',
        $repoRoot . '/vendor/autoload.php',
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

if (!$loadedVendor) {
    fwrite(STDERR, "Unable to locate vendor/autoload.php\n");
    exit(1);
}

if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
if (!class_exists(\FlexCMS\Render\CompileBlocks::class)) {
    require_once $repoRoot.'/tools/release/LocalAutoload.php';
    \FlexCMS\Release\LocalAutoload::register($repoRoot);
}

use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderModule;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;

$profile = isset($opts['profile']) ? (string) $opts['profile'] : ((string) (getenv('PROFILE') ?: 'cms'));
if (!in_array($profile, ['cms', 'store', 'studio'], true)) {
    fwrite(STDERR, "Unsupported --profile={$profile}\n");
    exit(2);
}

$releaseId = isset($opts['release']) ? (string) $opts['release'] : '';
if ($releaseId === '') {
    fwrite(STDERR, "Missing required --release=<releaseId>\n");
    exit(2);
}

$sourceRoot = isset($opts['source-root']) ? rtrim((string) $opts['source-root'], '/') : $repoRoot;
if (!is_dir($sourceRoot)) {
    fwrite(STDERR, "Invalid --source-root={$sourceRoot}\n");
    exit(2);
}

$baseRelease = isset($opts['base-release']) ? (string) $opts['base-release'] : 'b1';
$defaultOut = (getcwd() !== false && getcwd() !== $repoRoot && is_writable(getcwd()))
    ? getcwd()
    : sys_get_temp_dir() . '/flexcms-render-' . $profile . '-' . $releaseId;
$outDir = isset($opts['out']) ? rtrim((string) $opts['out'], '/') : $defaultOut;
$cacheFile = isset($opts['cache-file'])
    ? (string) $opts['cache-file']
    : ($outDir . '/bootstrap/cache/flex-blocks.php');

$themeJson = json_decode((string) file_get_contents($repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
$workspaceJson = json_decode((string) file_get_contents($repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
$locksJson = json_decode((string) file_get_contents($repoRoot . '/profiles/locks.json'), true, flags: JSON_THROW_ON_ERROR);
$writersJson = json_decode((string) file_get_contents($repoRoot . '/profiles/writers.json'), true, flags: JSON_THROW_ON_ERROR);

$t01Verified = null;
$t01Root = $t01RootArg;

if ($isFixtures) {
    $themeplyDir = isset($opts['themeply-dir'])
        ? rtrim((string) $opts['themeply-dir'], '/')
        : ((string) (getenv('THEMEPLY_CSS_DIR') ?: ($repoRoot . '/tests/Fixtures/themeply/packages/css')));
} else {
    if (!is_dir($t01Root)) {
        fwrite(STDERR, "Missing T01 root directory: {$t01Root}\n");
        exit(3);
    }

    $planFile = is_file($t01Root . '/bootstrap/plan.json')
        ? ($t01Root . '/bootstrap/plan.json')
        : ($t01Root . '/plan.json');
    if (!is_file($planFile)) {
        fwrite(STDERR, "Missing T01 bootstrap/plan.json in {$t01Root}\n");
        exit(3);
    }
    $plan = json_decode((string) file_get_contents($planFile), true, flags: JSON_THROW_ON_ERROR);
    if (($plan['profile'] ?? null) !== $profile) {
        fwrite(STDERR, "T01 plan profile mismatch: expected {$profile}, got " . ($plan['profile'] ?? 'null') . "\n");
        exit(3);
    }

    $t01LockFile = $t01Root . '/composer.lock';
    $profileLockFile = $repoRoot . "/profiles/{$profile}/composer.lock";
    if (!is_file($t01LockFile) || !is_file($profileLockFile)) {
        fwrite(STDERR, "Missing composer.lock for T01 lock verification in {$t01Root}\n");
        exit(3);
    }
    $actualT01Lock = (string) hash_file('sha256', $t01LockFile);
    $expectedProfileLock = (string) hash_file('sha256', $profileLockFile);
    $declaredLock = (string) ($plan['lock'] ?? '');
    if (
        !isset($locksJson[$profile])
        || !hash_equals((string) $locksJson[$profile], $expectedProfileLock)
        || !hash_equals($expectedProfileLock, $actualT01Lock)
        || !hash_equals($actualT01Lock, $declaredLock)
    ) {
        fwrite(STDERR, "T01 lock verification failed for profile {$profile}\n");
        exit(3);
    }

    if (!isset($plan['modules']['axiomasoft/corex-media'])) {
        fwrite(STDERR, "T01 plan missing axiomasoft/corex-media\n");
        exit(3);
    }
    foreach ($writersJson as [$writerKey, $writerOwner, $writerProfiles]) {
        if (in_array($profile, $writerProfiles, true) && (($plan['writers'][$writerKey] ?? null) !== $writerOwner)) {
            fwrite(STDERR, "T01 plan writer mismatch for {$writerKey}: expected {$writerOwner}\n");
            exit(3);
        }
    }

    $installedJson = $t01Root . '/vendor/composer/installed.json';
    if (!is_file($installedJson)) {
        fwrite(STDERR, "Missing T01 vendor/composer/installed.json in {$t01Root}\n");
        exit(3);
    }
    $installed = json_decode((string) file_get_contents($installedJson), true, flags: JSON_THROW_ON_ERROR);
    $installedNames = array_column($installed['packages'] ?? [], 'name');
    if (!in_array('axiomasoft/packman-modules', $installedNames, true)) {
        fwrite(STDERR, "T01 vendor missing axiomasoft/packman-modules\n");
        exit(3);
    }
    if ($profile !== 'store') {
        foreach ($installedNames as $pkgName) {
            if (str_starts_with((string) $pkgName, 'axiomasoft/commerz')) {
                fwrite(STDERR, "Forbidden commerce package {$pkgName} in profile {$profile}\n");
                exit(3);
            }
        }
    }

    if (!is_file($t01HandoffPath)) {
        fwrite(STDERR, "Missing T01 handoff receipt at {$t01HandoffPath}\n");
        exit(3);
    }
    $handoff = json_decode((string) file_get_contents($t01HandoffPath), true, flags: JSON_THROW_ON_ERROR);
    $handoffProfile = $handoff['profiles'][$profile] ?? null;
    if (
        !is_array($handoffProfile)
        || !hash_equals($declaredLock, (string) ($handoffProfile['lock'] ?? ''))
        || !hash_equals((string) hash_file('sha256', $planFile), (string) ($handoffProfile['plan'] ?? ''))
    ) {
        fwrite(STDERR, "T01 handoff receipt mismatch for profile {$profile}\n");
        exit(3);
    }

    if (!is_file($t01AssetsPath)) {
        fwrite(STDERR, "Missing T01 assets.json at {$t01AssetsPath}\n");
        exit(3);
    }
    $t01Assets = json_decode((string) file_get_contents($t01AssetsPath), true, flags: JSON_THROW_ON_ERROR);
    if (
        ($t01Assets['commit'] ?? null) !== $workspaceJson['themeon']['commit']
        || ($t01Assets['lock'] ?? null) !== $themeJson['lock']
        || ($t01Assets['sourceSha256'] ?? null) !== $themeJson['sha256']
    ) {
        fwrite(STDERR, "T01 assets.json provenance mismatch\n");
        exit(3);
    }
    $expectedAccent = $themeJson['variants'][$profile] ?? null;
    if ($expectedAccent === null || ($t01Assets['variants'][$profile] ?? null) !== $expectedAccent) {
        fwrite(STDERR, "T01 assets.json accent mismatch for {$profile}\n");
        exit(3);
    }
    if (!isset($t01Assets['entry']) || !is_string($t01Assets['entry'])) {
        fwrite(STDERR, "T01 assets.json missing entry CSS\n");
        exit(3);
    }
    $entryCssFile = $t01Root . '/public/' . $t01Assets['entry'];
    if (!is_file($entryCssFile) || !hash_equals((string) $t01Assets['sha256'], (string) hash_file('sha256', $entryCssFile))) {
        fwrite(STDERR, "T01 public entry CSS mismatch: {$entryCssFile}\n");
        exit(3);
    }
    $entryCssBody = (string) file_get_contents($entryCssFile);
    if (!str_contains($entryCssBody, ":root{--accent:{$expectedAccent}}")) {
        fwrite(STDERR, "T01 public entry CSS missing profile accent {$expectedAccent}\n");
        exit(3);
    }

    $themeplyDir = isset($opts['themeply-dir'])
        ? rtrim((string) $opts['themeply-dir'], '/')
        : ((string) (getenv('THEMEPLY_CSS_DIR') ?: (is_dir('/theme/packages/css') ? '/theme/packages/css' : '')));
    if ($themeplyDir === '' || !is_dir($themeplyDir)) {
        fwrite(STDERR, "Production build requires verified Themeply CSS directory (--themeply-dir or THEMEPLY_CSS_DIR)\n");
        exit(3);
    }

    $t01Verified = [
        'planProfile' => $plan['profile'],
        'planLock' => $declaredLock,
        'writers' => $plan['writers'] ?? [],
        'entryCss' => $t01Assets['entry'],
        'entryCssSha256' => $t01Assets['sha256'],
        'accent' => $expectedAccent,
    ];
}

$previousRegistry = null;
if (isset($opts['previous-cache'])) {
    $prevCache = (string) $opts['previous-cache'];
    $prevBladeDir = isset($opts['previous-blade-dir']) ? (string) $opts['previous-blade-dir'] : ($outDir . '/storage/framework/views');
    $prevAssetsDir = isset($opts['previous-assets-dir']) ? (string) $opts['previous-assets-dir'] : ($outDir . '/public/assets');
    $prevSourceRoot = isset($opts['previous-source-root']) ? rtrim((string) $opts['previous-source-root'], '/') : $sourceRoot;
    $prevRootMap = [
        'pkg:flexcms/content' => $prevSourceRoot . '/packages/content',
        ...($profile === 'store' ? ['pkg:flexcms/storefront' => $prevSourceRoot.'/packages/storefront'] : []),
        'pkg:studio/pickup' => $prevSourceRoot . '/packages/studio-pickup',
        'theme:agency' => $prevSourceRoot . '/themes/agency',
        'theme:showcase' => $prevSourceRoot . '/themes/showcase',
        'project:s1' => $prevSourceRoot . '/projects/s1',
    ];
    try {
        $previousRegistry = BlockRegistry::fromCacheFile($prevCache, $prevRootMap, $prevBladeDir, $prevAssetsDir);
    } catch (DomainException|RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(4);
    }
}

$textMediaDefFile = $sourceRoot . '/packages/content/blocks/TextMedia/Definition.php';
$pickupDefFile = $sourceRoot . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
if (!is_file($textMediaDefFile) || !is_file($pickupDefFile)) {
    fwrite(STDERR, "Missing host block definitions under source root {$sourceRoot}\n");
    exit(2);
}
require_once $textMediaDefFile;
require_once $pickupDefFile;

$renderModule = (new RenderModule())->manifest();
$sources = [
    new BlockPackageSource(
        (new \FlexCMS\Content\ContentModule())->manifest(),
        $sourceRoot . '/packages/content',
        'FlexCMS\\Content\\Blocks\\',
    ),
    new BlockPackageSource(
        ModuleManifest::make('studio/pickup')->title('Studio Pickup')->components([PickupDefinition::class]),
        $sourceRoot . '/packages/studio-pickup',
        'Studio\\Pickup\\Blocks\\',
    ),
];

if ($profile === 'store') {
    require_once $sourceRoot.'/packages/storefront/blocks/OfferGrid/Definition.php';
    $sources[] = new BlockPackageSource(
        ModuleManifest::make('flexcms/storefront')->components([\FlexStore\Storefront\Blocks\OfferGrid\Definition::class]),
        $sourceRoot.'/packages/storefront', 'FlexStore\\Storefront\\Blocks\\',
    );
}

$includeStudioProjects = ($profile === 'studio') && ($releaseId !== 'b1');

$inputs = new ReleaseInputs(
    releaseId: $releaseId,
    baseRelease: $baseRelease,
    profile: $profile,
    sources: $sources,
    themes: [$sourceRoot . '/themes/agency', $sourceRoot . '/themes/showcase'],
    projects: $includeStudioProjects ? ['s1' => $sourceRoot . '/projects/s1'] : [],
    allowedRoots: [
        $sourceRoot . '/packages/content',
        $sourceRoot . '/packages/studio-pickup',
        ...($profile === 'store' ? [$sourceRoot.'/packages/storefront'] : []),
        $sourceRoot . '/themes',
        $sourceRoot . '/projects',
    ],
    cacheFile: $cacheFile,
    bladeCacheDir: $outDir . '/storage/framework/views',
    publicAssetsDir: $outDir . '/public/assets',
    themeply: [
        'commit' => $workspaceJson['themeon']['commit'],
        'lock' => $themeJson['lock'],
        'export' => './reset.css',
        'sourceSha256' => $themeJson['sha256'],
        'packageJsonPath' => $themeplyDir . '/package.json',
        'distDir' => $themeplyDir . '/dist',
        'variants' => $themeJson['variants'],
    ],
    previousRegistry: $previousRegistry,
    oldAssetsRequired: isset($opts['old-assets-required']),
);

try {
    (new \FlexCMS\Render\Themes\BuildTokens())->verify($inputs->themes, $inputs->allowedRoots);
    $compilePolicy = new \FlexCMS\Render\BlockCompilePolicy(
        $profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'],
    );
    $registry = (new CompileBlocks(policy: $compilePolicy))->handle($inputs);
} catch (DomainException|RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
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
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
