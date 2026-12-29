<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;
use CoreX\Schema\Data\SchemaComposition;
use FlexCMS\Extensions\Packman\DeclarativeBlockModule;
use FlexStore\Storefront\SchemaSets;

require __DIR__.'/CompileProfile.php';
require_once __DIR__.'/LocalAutoload.php';

$workspace = (new ReadWorkspace)->read(__DIR__.'/../../config/platform/workspace.json');
$cwd = getcwd();
if ($cwd === false) {
    throw new \RuntimeException('missing cwd');
}
$cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$plan = (new CompileProfile)->handle(new ProfileInput(asString($cliArgs[1] ?? null, 'missing profile arg'), $cwd, $workspace));
foreach (['bootstrap/cache', 'storage/framework/views', 'storage/framework/cache', 'storage/logs', 'config', 'public'] as $dir) {
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}
foreach (['corex' => 'corex/core', 'corex-access' => 'corex/access', 'packman' => 'packman/core', 'modules' => 'packman/modules'] as $key => $package) {
    copy("vendor/$package/config/$key.php", "config/$key.php");
}
copy(__DIR__.'/../../app/Bridge/Boot/app.php', 'bootstrap/app.php');
foreach (['ProfileBootPlan', 'ProfileRuntimeContextAdapter', 'ProfileServiceProvider', 'CapturedApplication'] as $class) {
    copy(__DIR__."/../../app/Bridge/Boot/$class.php", "bootstrap/$class.php");
}
$copyTree = static function (string $source, string $dest) use (&$copyTree): void {
    check(! is_link($source), "symlink $source");
    if (! is_dir($dest)) {
        mkdir($dest, 0755, true);
    }
    foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $item) {
        assert($item instanceof \SplFileInfo);
        $target = $dest.'/'.$item->getFilename();
        check(! $item->isLink(), "symlink $target");
        if ($item->isDir()) {
            $copyTree($item->getPathname(), $target);
        } elseif ($item->isFile()) {
            check(copy($item->getPathname(), $target), "copy $target");
        }
    }
};
foreach (['src', 'database'] as $sub) {
    $copyTree(__DIR__."/../../packages/system/$sub", "packages/system/$sub");
}
$copyTree(__DIR__.'/../../packages/site', 'packages/site');
if ($plan->profile === 'store') {
    foreach (['src', 'database', 'routes', 'views', 'config', 'blocks'] as $part) {
        $copyTree(__DIR__."/../../packages/storefront/$part", "packages/storefront/$part");
    }
}
$copyTree(__DIR__.'/../../app/Bridge/Admin', 'bootstrap/Admin');
foreach (['app/Providers/Filament', 'app/Filament', 'lang'] as $dir) {
    $source = __DIR__.'/../../'.$dir;
    if (is_dir($source)) {
        $copyTree($source, $dir);
    }
}
LocalAutoload::write($cwd);
LocalAutoload::register($cwd);
if (! is_dir('config/platform')) {
    mkdir('config/platform', 0755, true);
}
copy(__DIR__.'/../../config/platform/schema-map.json', 'config/platform/schema-map.json');
if ($plan->profile === 'store') {
    /** @var array<string, mixed> $baseSchemaMap */
    $baseSchemaMap = readJson('config/platform/schema-map.json');
    /** @var array<string, mixed> $storeDelta */
    $storeDelta = readJson(__DIR__.'/../../packages/storefront/schema-delta.json');
    $map = SchemaSets::extend($baseSchemaMap, $storeDelta);
    $bytes = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    check(file_put_contents('config/platform/schema-map.json', $bytes) === strlen($bytes), 'write Storefront schema');
    $plan = new ProfileBootPlan(
        profile: $plan->profile,
        providers: $plan->providers,
        modules: $plan->modules,
        permissions: $plan->permissions,
        writers: $plan->writers,
        lock: $plan->lock,
        schemaMap: hash('sha256', $bytes),
        schemaModules: $plan->schemaModules,
        release: $plan->release,
    );
}
$current = ($argv[2] ?? null) === '--current';
if ($current || ($argv[2] ?? null) === '--with-schema-modules') {
    check(in_array($plan->profile, ['cms', 'store'], true), 'unsupported module profile');
    $modules = $plan->modules;
    foreach (SchemaComposition::CURRENT as $owner => $version) {
        $target = SchemaComposition::directory($owner);
        $source = __DIR__.'/../../'.$target;
        foreach (['database', 'src'] as $part) {
            $copyTree("$source/$part", "$target/$part");
        }
        foreach (['schema-map.json', 'schema-delta.json'] as $file) {
            if (is_file("$source/$file")) {
                check(copy("$source/$file", "$target/$file"), "copy $target/$file");
            }
        }
    }
    LocalAutoload::write($cwd);
    LocalAutoload::register($cwd);
    // SitePanel registers Extensions after Sites. RunInstall compares the ordered registry.
    $name = (new DeclarativeBlockModule)->manifest()->composerName;
    check(! array_key_exists($name, $modules), "duplicate module $name");
    $modules[$name] = DeclarativeBlockModule::class;
    /** @var array<string, mixed> $currentSchemaMap */
    $currentSchemaMap = readJson('config/platform/schema-map.json');
    $map = SchemaComposition::build($currentSchemaMap, $plan->profile, $cwd, SchemaComposition::CURRENT);
    $bytes = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    check(file_put_contents('config/platform/schema-map.json', $bytes) === strlen($bytes), 'write composed schema');
    $plan = new ProfileBootPlan(
        profile: $plan->profile,
        providers: $plan->providers,
        modules: $modules,
        permissions: $plan->permissions,
        writers: $plan->writers,
        lock: $plan->lock,
        schemaMap: hash('sha256', $bytes),
        schemaModules: SchemaComposition::CURRENT,
        release: $plan->release,
    );
}
if ($current) {
    require __DIR__.'/current.php';
    $plan = prepareCurrent(
        $plan,
        $copyTree,
        asString($cliArgs[3] ?? null, 'missing theme arg'),
        asString($cliArgs[4] ?? null, 'missing release id arg'),
    );
}
$fields = get_object_vars($plan);
if (! $current) {
    unset($fields['release']);
}
$bytes = json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
check(file_put_contents('bootstrap/plan.json', $bytes) === strlen($bytes), 'write boot plan');
if (! $current) {
    file_put_contents('artisan', <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/vendor/autoload.php';
if (is_file(__DIR__.'/bootstrap/local-autoload.php')) {
    require_once __DIR__.'/bootstrap/local-autoload.php';
}
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput(), new ConsoleOutput());
$kernel->terminate($input, $status);
exit($status);

PHP);
    chmod('artisan', 0755);
}
echo hash('sha256', $bytes), "\n";
