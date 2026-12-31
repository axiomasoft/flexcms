<?php

declare(strict_types=1);

use Flex\Content\Preview\PreviewTicketStore;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Laravel\WorkQueueBoundary;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Kernel\Database\StateMachineSqlGuard;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Adapters\ExtensionDisplay;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Runtime\TenantSqlGuard;
use Flex\Site\Capabilities\SiteCapabilities;

/*
|--------------------------------------------------------------------------
| Laravel Octane & Long-Running Worker Configuration
|--------------------------------------------------------------------------
|
| Safe to ship without `laravel/octane` installed (used on Classic topology
| and any FrankenPHP / RoadRunner / Swoole worker deployment).
| All FlexCMS mutable singletons implement `Flex\Kernel\Runtime\Resettable`
| and are automatically reset via `OctaneLifecycleSubscriber` and
| `WorkerStateRegistry`.
|
*/

return [
    'server' => env('OCTANE_SERVER', 'frankenphp'),

    'https' => (bool) env('OCTANE_HTTPS', false),

    'listeners' => [],

    'warm' => [],

    'flush' => [
        ContextStateHolder::class,
        LocalWorkTransactions::class,
        WorkQueueBoundary::class,
        EnsureModuleActive::class,
        PanelContributionRegistry::class,
        SiteCapabilities::class,
        PersistentReleaseStore::class,
        ReleaseStore::class,
        CandidateStore::class,
        ExtensionDisplay::class,
        PreviewTicketStore::class,
        StateMachineSqlGuard::class,
        TenantSqlGuard::class,
    ],

    'cache' => [
        'rows' => 1000,
        'bytes' => 10000,
    ],

    'tables' => [],

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'core/*/src/**/*.php',
        'packages/*/src/**/*.php',
        'studio/**/*.php',
        'themes/**/*.php',
    ],

    'garbage' => 50,

    'max_execution_time' => 30,
];
