<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing') || ! in_array(getenv('DB_HOST'), ['t01-'.getenv('PROFILE'), 't01-full'], true)
    || DB::connection()->getDatabaseName() !== getenv('PROFILE')) {
    throw new RuntimeException('isolated P1 databases only');
}
$paths = ['vendor/axiomasoft/packman-modules/database/migrations/tenant'];
foreach (glob('vendor/axiomasoft/commerz*/database/migrations', GLOB_ONLYDIR) as $path) {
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
