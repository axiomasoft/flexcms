<?php
declare(strict_types=1);
namespace FlexCMS\Release;

require __DIR__.'/CompileProfile.php';

$workspace = (new ReadWorkspace)->read(__DIR__.'/../../profiles/workspace.json');
$plan = (new CompileProfile)->handle(new ProfileInput($argv[1], getcwd(), $workspace));
foreach (['bootstrap/cache','storage/framework/views','storage/framework/cache','storage/logs','config','public'] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}
file_put_contents('bootstrap/plan.json', json_encode($plan, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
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
    if (!is_dir($dest)) {
        mkdir($dest, 0755, true);
    }
    foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $item) {
        $target = $dest.'/'.$item->getFilename();
        if ($item->isDir()) {
            $copyTree($item->getPathname(), $target);
        } elseif ($item->isFile()) {
            copy($item->getPathname(), $target);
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
echo hash_file('sha256', 'bootstrap/plan.json'), "\n";
