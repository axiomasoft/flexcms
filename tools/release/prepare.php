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
echo hash_file('sha256', 'bootstrap/plan.json'), "\n";
