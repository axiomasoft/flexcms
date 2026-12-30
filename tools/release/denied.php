<?php

declare(strict_types=1);

use FlexCMS\Foundation\Context\Exceptions\ScopeAuthorityUnavailable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

$cwd = getcwd();
if ($cwd === false) {
    throw new RuntimeException('missing cwd');
}
require $cwd.'/vendor/autoload.php';
$app = require $cwd.'/bootstrap/app.php';
assert($app instanceof Application);
$app->make(Kernel::class)->bootstrap();
$currentDb = DB::selectOne('select current_database() as db');
if (! $app->environment('testing') || getenv('PROFILE') !== 'cms' || getenv('SITES_TOPOLOGY') !== false
    || ! is_object($currentDb) || ! property_exists($currentDb, 'db') || $currentDb->db !== getenv('DB_DATABASE')) {
    throw new RuntimeException('isolated CMS without topology required');
}

$lifecycle = $app->make(ModuleLifecycle::class);
$snapshot = static fn (): array => DB::table('mod_modules')->selectRaw('to_jsonb(mod_modules)::text as state')
    ->orderBy('state')->pluck('state')->all();
for ($i = 0; $i < 2; $i++) {
    $before = $snapshot();
    try {
        $lifecycle->enable('flexcms/dam');
        throw new RuntimeException('unexpected enable');
    } catch (ScopeAuthorityUnavailable $error) {
        DB::purge();
        $after = $snapshot();
        if ($error->getMessage() !== 'sites.topology' || $before !== $after) {
            throw $error;
        }
        echo $error::class, ' ', $error->getMessage(), ' rows ', count($before), ' -> ', count($after), "\n";
    }
}
