<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\CurrentHost;
use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Content\ContentModule;
use FlexCMS\Delivery\Installation\ReleaseFiles;
use FlexCMS\Delivery\Trust\TrustRoots;
use FlexCMS\Extensions\Blocks\Notice\Definition as Notice;
use FlexCMS\Forms\FormsModule;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexStore\Storefront\Blocks\OfferGrid\Definition as OfferGrid;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\PickupModule;
use Studio\Pickup\PickupServiceProvider;
use Tests\Support\Publisher\PublisherKeyring;

/** Complete the T26 composition in a fresh publisher root, before modules:compile. */
function prepareCurrent(ProfileBootPlan $plan, callable $copyTree, string $theme, string $id): ProfileBootPlan
{
    check(readJson('vendor/composer/installed.json')['dev'] === false, 'production vendor required');

    return composeHost($plan, $copyTree, $theme, $id);
}

/** Shared host composition for the publisher and the disposable PG acceptance fixture. */
function composeHost(ProfileBootPlan $plan, callable $copyTree, string $theme, string $id): ProfileBootPlan
{
    $repo = dirname(__DIR__, 2);
    $root = getcwd();
    foreach (['app/Publication', 'installer/src', 'packages/render/src', 'packages/content/resources',
        'packages/content/blocks', 'packages/studio-pickup/blocks', 'packages/extensions/blocks', 'packages/forms/resources', 'packages/forms/blocks',
        'themes/agency', 'themes/showcase'] as $part) {
        $copyTree("$repo/$part", $part);
    }
    mkdir('app/Providers');
    check(copy("$repo/app/Providers/PublicationBindings.php", 'app/Providers/PublicationBindings.php'), 'copy app/Providers/PublicationBindings.php');
    check(copy("$repo/app/Bridge/Boot/CurrentHost.php", 'bootstrap/CurrentHost.php'), 'copy CurrentHost');
    foreach (['health.php', 'HEALTH.md'] as $file) {
        check(copy(__DIR__."/$file", "bootstrap/$file"), "copy $file");
    }
    require_once __DIR__.'/LocalAutoload.php';
    LocalAutoload::write($root);
    LocalAutoload::register($root);
    require_once 'bootstrap/CurrentHost.php';

    $assets = readJson("$repo/profiles/theme.json");
    $lock = file_get_contents("$theme/pnpm-lock.yaml");
    check(hash('sha256', $lock) === $assets['lock'], 'theme lock');
    $sources = [
        new BlockPackageSource((new ContentModule)->manifest(), "$root/packages/content", 'FlexCMS\\Content\\Blocks\\'),
        new BlockPackageSource((new FormsModule)->manifest(), "$root/packages/forms", 'FlexCMS\\Forms\\Blocks\\'),
        new BlockPackageSource((new PickupModule)->manifest(), "$root/packages/studio-pickup", 'Studio\\Pickup\\Blocks\\'),
        new BlockPackageSource(ModuleManifest::make('flexcms/extensions')->components([Notice::class]),
            "$root/packages/extensions", 'FlexCMS\\Extensions\\Blocks\\'),
    ];
    if ($plan->profile === 'store') {
        require_once 'packages/storefront/blocks/OfferGrid/Definition.php';
        $sources[] = new BlockPackageSource(ModuleManifest::make('flexcms/storefront')->components([OfferGrid::class]),
            "$root/packages/storefront", 'FlexStore\\Storefront\\Blocks\\');
    }
    $themes = ["$root/themes/agency", "$root/themes/showcase"];
    $policy = new BlockCompilePolicy(
        $plan->profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'],
    );
    $registry = (new CompileBlocks(policy: $policy))->handle(new ReleaseInputs(
        releaseId: $id, baseRelease: $id, profile: $plan->profile, sources: $sources,
        themes: $themes, projects: [], allowedRoots: [...array_column($sources, 'root'), ...$themes],
        cacheFile: "$root/bootstrap/cache/flex-blocks.php", bladeCacheDir: "$root/bootstrap/views",
        publicAssetsDir: "$root/public/assets",
        themeply: [
            'commit' => readJson("$repo/profiles/workspace.json")['themeon']['commit'],
            'lock' => $assets['lock'], 'sourceSha256' => $assets['sha256'], 'variants' => $assets['variants'],
            'packageJsonPath' => "$theme/packages/css/package.json", 'distDir' => "$theme/packages/css/dist",
        ],
    ));
    $registry->verifyIntegrity();
    $roots = [];
    foreach ($registry->rootMap as $alias => $path) {
        check(str_starts_with($path, "$root/"), "foreign block root $alias");
        $roots[$alias] = substr($path, strlen($root) + 1);
    }

    $files = [];
    $dirs = [...glob('packages/*/database/migrations'), ...glob('vendor/axiomasoft/*/database/migrations'), 'public/assets'];
    foreach ($dirs as $dir) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            check(! $file->isLink() && $file->isFile(), 'invalid release file');
            $files[$file->getPathname()] = file_get_contents($file->getPathname());
        }
    }
    $args = $_SERVER['argv'] ?? [];
    $useFixtureTrust = in_array('--fixture-trust', $args, true) || getenv('FLEXCMS_FIXTURE_TRUST') === '1';
    $signingKeyFile = null;
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--signing-key-file=')) {
            $signingKeyFile = substr($arg, 19);
        }
    }
    if ($signingKeyFile !== null && $signingKeyFile !== '') {
        $trustData = readJson($signingKeyFile);
        $trustRoots = TrustRoots::fromTrustSetJson(
            rawTrustSetJson: json_encode($trustData['trustSet'] ?? $trustData, JSON_THROW_ON_ERROR),
            version: (int) ($trustData['version'] ?? 1),
            rootKid: (string) ($trustData['rootKid'] ?? ''),
            rootPublicKeyB64: (string) ($trustData['rootPublicKeyB64'] ?? ''),
            allowedStudioIssuers: array_values($trustData['allowedStudioIssuers'] ?? []),
        );
    } elseif ($useFixtureTrust) {
        require_once "$repo/tests/Support/Publisher/PublisherKeyring.php";
        $trustRoots = PublisherKeyring::deterministicTestFixture()->trustRoots();
    } else {
        throw new \RuntimeException('Explicit --signing-key-file=<path> or --fixture-trust is required to sign release metadata.');
    }
    foreach (ReleaseFiles::metadata($files, $trustRoots, $lock, $plan->modules) as $path => $bytes) {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        check(file_put_contents($path, $bytes) === strlen($bytes), "write $path");
    }
    chmod('artisan', 0755);

    return new ProfileBootPlan(...[...get_object_vars($plan), 'release' => [
        'id' => $id, 'providers' => CurrentHost::PROVIDERS,
        'optionalProviders' => [PickupServiceProvider::class],
        'roots' => $roots,
        'schemaPlan' => hash_file('sha256', 'bootstrap/schema-plan.json'),
        'blocks' => hash_file('sha256', 'bootstrap/cache/flex-blocks.php'),
        'assets' => hash_file('sha256', 'public/build/manifest.json'),
    ]]);
}
