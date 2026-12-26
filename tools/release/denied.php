<?php

declare(strict_types=1);

use CoreX\Context\Exceptions\ScopeAuthorityUnavailable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || getenv('PROFILE') !== 'cms' || getenv('SITES_TOPOLOGY')
    || DB::selectOne('select current_database() as db')->db !== getenv('DB_DATABASE')) {
    throw new RuntimeException('isolated CMS without topology required');
}

$lifecycle = $app->make(ModuleLifecycle::class);
$snapshot = static fn () => DB::table('mod_modules')->selectRaw('to_jsonb(mod_modules)::text as state')
    ->orderBy('state')->pluck('state')->all();
for ($i = 0; $i < 2; $i++) {
    $before = $snapshot();
    try {
        $lifecycle->enable('axiomasoft/corex-media');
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
