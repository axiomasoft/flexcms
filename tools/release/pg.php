<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$cwd = getcwd();
if ($cwd === false) {
    throw new RuntimeException('missing cwd');
}
require $cwd.'/vendor/autoload.php';
$app = require $cwd.'/bootstrap/app.php';
assert($app instanceof Application);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$envProfile = getenv('PROFILE');
$profile = is_string($envProfile) ? $envProfile : '';
if (! $app->environment('testing') || ! in_array(getenv('DB_HOST'), ['t01-'.$profile, 't01-full'], true)
    || DB::connection()->getDatabaseName() !== $profile) {
    throw new RuntimeException('isolated P1 databases only');
}
$paths = ['vendor/axiomasoft/packman-modules/database/migrations/tenant'];
$commerzPaths = glob('vendor/axiomasoft/commerz*/database/migrations', GLOB_ONLYDIR);
foreach ($commerzPaths !== false ? $commerzPaths : [] as $path) {
    $paths[] = $path;
}
$action = $argv[1] ?? 'migrate';
if (! in_array($action, ['migrate', 'migrate:rollback'], true)) {
    throw new RuntimeException('unknown migration operation');
}
echo 'before ', json_encode(Schema::getTableListing()), "\n";
$status = $kernel->call($action, ['--path' => $paths]);
echo $kernel->output(), 'after ', json_encode(Schema::getTableListing()), "\n";
exit($status);
