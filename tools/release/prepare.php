<?php
declare(strict_types=1);
namespace FlexCMS\Release;

use App\Bridge\Boot\ProfileBootPlan;
use FlexCMS\Delivery\Schema\SchemaComposition;
use FlexCMS\Extensions\Packman\DeclarativeBlockModule;

require __DIR__.'/CompileProfile.php';

$workspace = (new ReadWorkspace)->read(__DIR__.'/../../profiles/workspace.json');
$plan = (new CompileProfile)->handle(new ProfileInput($argv[1], getcwd(), $workspace));
foreach (['bootstrap/cache','storage/framework/views','storage/framework/cache','storage/logs','config','public'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}
foreach (['corex'=>'corex','corex-access'=>'corex-access','packman'=>'packman','modules'=>'packman-modules'] as $key => $package) {
    copy("vendor/axiomasoft/$package/config/$key.php", "config/$key.php");
}
copy(__DIR__.'/../../app/Bridge/Boot/app.php', 'bootstrap/app.php');
foreach (['ProfileBootPlan','ProfileServiceProvider','CapturedApplication'] as $class) {
    copy(__DIR__."/../../app/Bridge/Boot/$class.php", "bootstrap/$class.php");
}
if ($plan->profile === 'store') {
    copy(__DIR__.'/../../app/Bridge/Boot/StorefrontServiceProvider.php', 'bootstrap/StorefrontServiceProvider.php');
}
$copyTree = static function (string $source, string $dest) use (&$copyTree): void {
    check(!is_link($source), "symlink $source");
    if (!is_dir($dest)) {
        mkdir($dest, 0755, true);
    }
    foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $item) {
        $target = $dest.'/'.$item->getFilename();
        check(!$item->isLink(), "symlink $target");
        if ($item->isDir()) {
            $copyTree($item->getPathname(), $target);
        } elseif ($item->isFile()) {
            check(copy($item->getPathname(), $target), "copy $target");
        }
    }
};
foreach (['src', 'database'] as $sub) {
    $copyTree(__DIR__."/../../packages/delivery/$sub", "packages/delivery/$sub");
}
$copyTree(__DIR__.'/../../packages/sites', 'packages/sites');
if ($plan->profile === 'store') {
    foreach (['src', 'database', 'routes', 'views', 'config', 'blocks'] as $part) {
        $copyTree(__DIR__."/../../packages/storefront/$part", "packages/storefront/$part");
    }
}
$copyTree(__DIR__.'/../../app/Bridge/Admin', 'bootstrap/Admin');
if (!is_dir('profiles')) {
    mkdir('profiles', 0755, true);
}
copy(__DIR__.'/../../profiles/schema-map.json', 'profiles/schema-map.json');
if ($plan->profile === 'store') {
    require_once 'packages/delivery/src/Schema/autoload.php';
    require_once 'packages/storefront/src/autoload.php';
    $map = \FlexStore\Storefront\SchemaSets::extend(readJson('profiles/schema-map.json'),
        readJson(__DIR__.'/../../packages/storefront/schema-delta.json'));
    $bytes = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    check(file_put_contents('profiles/schema-map.json', $bytes) === strlen($bytes), 'write Storefront schema');
    $plan = new ProfileBootPlan(...[...get_object_vars($plan), 'schemaMap' => hash('sha256', $bytes)]);
}
$current = ($argv[2] ?? null) === '--current';
if ($current || ($argv[2] ?? null) === '--with-schema-modules') {
    check(in_array($plan->profile, ['cms', 'store'], true), 'unsupported module profile');
    require_once 'packages/delivery/src/Schema/autoload.php';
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
        // SitePanel registers Extensions after Sites. RunInstall compares the ordered registry.
        if ($owner === 'flexcms/extensions') {
            require_once "$target/src/autoload.php";
            $name = (new DeclarativeBlockModule)->manifest()->composerName;
            check(!array_key_exists($name, $modules), "duplicate module $name");
            $modules[$name] = DeclarativeBlockModule::class;
        }
    }
    require_once 'packages/content/src/autoload.php';
    require_once 'packages/studio-pickup/src/autoload.php';
    $map = SchemaComposition::build(readJson('profiles/schema-map.json'), $plan->profile, getcwd(), SchemaComposition::CURRENT);
    $bytes = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    check(file_put_contents('profiles/schema-map.json', $bytes) === strlen($bytes), 'write composed schema');
    $plan = new ProfileBootPlan(...[...get_object_vars($plan), 'schemaMap' => hash('sha256', $bytes),
        'schemaModules' => SchemaComposition::CURRENT, 'modules' => $modules]);
}
if ($current) {
    require __DIR__.'/current.php';
    $plan = prepareCurrent($plan, $copyTree, $argv[3], $argv[4]);
}
$fields = get_object_vars($plan);
if (!$current) {
    unset($fields['release']);
}
$bytes = json_encode($fields, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
check(file_put_contents('bootstrap/plan.json', $bytes) === strlen($bytes), 'write boot plan');
if (!$current) {
    file_put_contents('artisan', <<<'PHP'
#!/usr/bin/env php
<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput(), new ConsoleOutput());
$kernel->terminate($input, $status);
exit($status);

PHP);
    chmod('artisan', 0755);
}
echo hash('sha256', $bytes), "\n";
