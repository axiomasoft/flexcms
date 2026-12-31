<?php

declare(strict_types=1);

use Flex\Content\Preview\PreviewTicketStore;
use Flex\Foundation\Context\ContextStateHolder;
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
| Note: `OctaneServiceProvider::register()` uses top-level `mergeConfigFrom()`,
| so leaving `listeners` or `warm` empty would wipe Octane's built-in resets.
| Both arrays MUST stay populated with the canonical Octane lists.
|
*/

$octaneClass = 'Laravel\\Octane\\Octane';
$octaneInstalled = class_exists($octaneClass);

$defaultOperationListeners = $octaneInstalled
    ? $octaneClass::prepareApplicationForNextOperation()
    : [
        'Laravel\\Octane\\Listeners\\CreateConfigurationSandbox',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToAuthorizationGate',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToBroadcastManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToDatabaseManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToDatabaseSessionHandler',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToFilesystemManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToHttpKernel',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToMailManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToNotificationChannelManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToPipelineHub',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToCacheManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToSessionManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToQueueManager',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToRouter',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToValidationFactory',
        'Laravel\\Octane\\Listeners\\GiveNewApplicationInstanceToViewFactory',
        'Laravel\\Octane\\Listeners\\FlushDatabaseRecordModificationState',
        'Laravel\\Octane\\Listeners\\FlushDatabaseQueryLog',
        'Laravel\\Octane\\Listeners\\RefreshQueryDurationHandling',
        'Laravel\\Octane\\Listeners\\FlushLogContext',
        'Laravel\\Octane\\Listeners\\FlushArrayCache',
        'Laravel\\Octane\\Listeners\\FlushMonologState',
        'Laravel\\Octane\\Listeners\\FlushStrCache',
        'Laravel\\Octane\\Listeners\\FlushTranslatorCache',
        'Laravel\\Octane\\Listeners\\FlushAuthenticationState',
    ];

$defaultRequestListeners = $octaneInstalled
    ? $octaneClass::prepareApplicationForNextRequest()
    : [
        'Laravel\\Octane\\Listeners\\GiveNewRequestInstanceToApplication',
        'Laravel\\Octane\\Listeners\\GiveNewRequestInstanceToPaginator',
        'Laravel\\Octane\\Listeners\\FlushQueuedCookies',
        'Laravel\\Octane\\Listeners\\FlushSessionState',
        'Laravel\\Octane\\Listeners\\FlushLocaleState',
    ];

$defaultWarm = $octaneInstalled
    ? $octaneClass::defaultServicesToWarm()
    : [
        'auth',
        'cache',
        'cache.store',
        'config',
        'cookie',
        'db',
        'db.factory',
        'encrypter',
        'files',
        'hash',
        'log',
        'router',
        'routes',
        'session',
        'session.store',
        'translator',
        'url',
        'view',
    ];

return [
    'server' => env('OCTANE_SERVER', 'frankenphp'),

    'https' => (bool) env('OCTANE_HTTPS', false),

    'listeners' => [
        'Laravel\\Octane\\Events\\WorkerStarting' => [
            'Laravel\\Octane\\Listeners\\EnsureUploadedFilesAreValid',
            'Laravel\\Octane\\Listeners\\EnsureUploadedFilesCanBeMoved',
        ],
        'Laravel\\Octane\\Events\\RequestReceived' => [
            ...$defaultOperationListeners,
            ...$defaultRequestListeners,
        ],
        'Laravel\\Octane\\Events\\TaskReceived' => [
            ...$defaultOperationListeners,
        ],
        'Laravel\\Octane\\Events\\TickReceived' => [
            ...$defaultOperationListeners,
        ],
        'Laravel\\Octane\\Events\\OperationTerminated' => [
            'Laravel\\Octane\\Listeners\\FlushOnce',
            'Laravel\\Octane\\Listeners\\FlushTemporaryContainerInstances',
        ],
        'Laravel\\Octane\\Events\\WorkerErrorOccurred' => [
            'Laravel\\Octane\\Listeners\\ReportException',
            'Laravel\\Octane\\Listeners\\StopWorkerIfNecessary',
        ],
        'Laravel\\Octane\\Events\\WorkerStopping' => [
            'Laravel\\Octane\\Listeners\\CloseMonologHandlers',
        ],
    ],

    'warm' => $defaultWarm,

    'flush' => [
        ContextStateHolder::class,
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
