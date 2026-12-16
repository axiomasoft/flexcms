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
    'themeply-dir::',
    't01-root::',
    't01-assets::',
    'previous-cache::',
    'previous-blade-dir::',
    'previous-assets-dir::',
    'old-assets-required',
]);

$t01RootArg = isset($opts['t01-root']) ? rtrim((string) $opts['t01-root'], '/') : null;
$autoloadCandidates = array_values(array_filter([
    getcwd() . '/vendor/autoload.php',
    $t01RootArg !== null ? $t01RootArg . '/vendor/autoload.php' : null,
    '/app/vendor/autoload.php',
    $repoRoot . '/vendor/autoload.php',
]));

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

require_once $repoRoot . '/packages/render/autoload.php';

use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderModule;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;

$profile = isset($opts['profile']) ? (string) $opts['profile'] : ((string) (getenv('PROFILE') ?: 'cms'));
$releaseId = isset($opts['release']) ? (string) $opts['release'] : '';
if ($releaseId === '') {
    fwrite(STDERR, "Missing required --release=<releaseId>\n");
    exit(2);
}

$baseRelease = isset($opts['base-release']) ? (string) $opts['base-release'] : 'b1';
$defaultOut = (getcwd() !== false && getcwd() !== $repoRoot && is_writable(getcwd()))
    ? getcwd()
    : sys_get_temp_dir() . '/flexcms-render-' . $profile . '-' . $releaseId;
$outDir = isset($opts['out']) ? rtrim((string) $opts['out'], '/') : $defaultOut;

$themeplyDir = isset($opts['themeply-dir'])
    ? rtrim((string) $opts['themeply-dir'], '/')
    : ((string) (getenv('THEMEPLY_CSS_DIR') ?: (is_dir('/theme/packages/css') ? '/theme/packages/css' : $repoRoot . '/tests/Fixtures/themeply/packages/css')));

$themeJson = json_decode((string) file_get_contents($repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
$workspaceJson = json_decode((string) file_get_contents($repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);

$t01Verified = null;
$t01Root = isset($opts['t01-root']) ? rtrim((string) $opts['t01-root'], '/') : null;
$t01AssetsPath = isset($opts['t01-assets']) ? (string) $opts['t01-assets'] : null;

if ($t01Root !== null) {
    $planFile = $t01Root . '/bootstrap/plan.json';
    if (!is_file($planFile)) {
        fwrite(STDERR, "Missing T01 bootstrap/plan.json in {$t01Root}\n");
        exit(3);
    }
    $plan = json_decode((string) file_get_contents($planFile), true, flags: JSON_THROW_ON_ERROR);
    if (($plan['profile'] ?? null) !== $profile) {
        fwrite(STDERR, "T01 plan profile mismatch: expected {$profile}, got " . ($plan['profile'] ?? 'null') . "\n");
        exit(3);
    }
    if (!isset($plan['modules']['axiomasoft/corex-media'])) {
        fwrite(STDERR, "T01 plan missing axiomasoft/corex-media\n");
        exit(3);
    }
    $t01Verified['planProfile'] = $plan['profile'];
    $t01Verified['planLock'] = $plan['lock'] ?? null;
}

if ($t01AssetsPath !== null) {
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
    if ($t01Root !== null && isset($t01Assets['entry'])) {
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
        $t01Verified['entryCss'] = $t01Assets['entry'];
        $t01Verified['entryCssSha256'] = $t01Assets['sha256'];
    }
    $t01Verified['accent'] = $expectedAccent;
}

$previousRegistry = null;
if (isset($opts['previous-cache'])) {
    $prevCache = (string) $opts['previous-cache'];
    $prevBladeDir = isset($opts['previous-blade-dir']) ? (string) $opts['previous-blade-dir'] : ($outDir . '/storage/framework/views');
    $prevAssetsDir = isset($opts['previous-assets-dir']) ? (string) $opts['previous-assets-dir'] : ($outDir . '/public/assets');
    $rootMap = [
        'pkg:flexcms/content' => $repoRoot . '/packages/content',
        'pkg:studio/pickup' => $repoRoot . '/packages/studio-pickup',
        'theme:agency' => $repoRoot . '/themes/agency',
        'theme:showcase' => $repoRoot . '/themes/showcase',
        'project:s1' => $repoRoot . '/projects/s1',
    ];
    $previousRegistry = BlockRegistry::fromCacheFile($prevCache, $rootMap, $prevBladeDir, $prevAssetsDir);
}

$renderModule = (new RenderModule())->manifest();
$sources = [
    new BlockPackageSource(
        ModuleManifest::make('flexcms/content')->title('CMS Content')->components([TextMediaDefinition::class]),
        $repoRoot . '/packages/content',
        'FlexCMS\\Content\\Blocks\\',
    ),
    new BlockPackageSource(
        ModuleManifest::make('studio/pickup')->title('Studio Pickup')->components([PickupDefinition::class]),
        $repoRoot . '/packages/studio-pickup',
        'Studio\\Pickup\\Blocks\\',
    ),
];

$inputs = new ReleaseInputs(
    releaseId: $releaseId,
    baseRelease: $baseRelease,
    profile: $profile,
    sources: $sources,
    themes: [$repoRoot . '/themes/agency', $repoRoot . '/themes/showcase'],
    projects: ['s1' => $repoRoot . '/projects/s1'],
    allowedRoots: [
        $repoRoot . '/packages/content',
        $repoRoot . '/packages/studio-pickup',
        $repoRoot . '/themes',
        $repoRoot . '/projects',
    ],
    cacheFile: $outDir . '/bootstrap/cache/flex-blocks.php',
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

$registry = (new CompileBlocks())->handle($inputs);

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
