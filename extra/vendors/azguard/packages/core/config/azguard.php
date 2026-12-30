<?php

declare(strict_types=1);
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;

return [

    /*
    |--------------------------------------------------------------------------
    | Panels
    |--------------------------------------------------------------------------
    |
    | Panel providers of the application. A panel is a directory: its provider
    | describes the panel, and the permissions, policies and roles of the
    | panel live next to it. Providers of modules register themselves.
    |
    */

    'panels' => [
        'providers' => [
            // App\Guards\Admin\AdminGuardPanelProvider::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults for every panel
    |--------------------------------------------------------------------------
    |
    | A panel takes a setting from its provider, then from its plugins, then
    | from AzGuard::configurePanels(), and only then from here. The command
    | azguard:panels:list --settings shows where each value came from.
    |
    */

    'defaults' => [

        'models' => [
            'role_grant' => RoleGrant::class,
            'permission_grant' => PermissionGrant::class,
            'permission' => Permission::class,
        ],

        // Prefix of permission names: true is the panel id (admin.orders.view),
        // false turns it off. A custom prefix is set on the panel.
        'resource_prefix' => true,

        'cache' => [
            // A Laravel cache store; null keeps permission sets for the request only.
            'store' => null,
            'ttl' => 300,
            'generation' => 1,
        ],

        'consistency' => [
            'reads' => 'primary',           // primary | default
            'state_refresh' => 'request',   // request | check
        ],

        // Dispatch a decision event on every check, for diagnostics.
        'trace_decisions' => false,

        // Resolvers every panel tries after its own, in this order. A panel names the tenant and the assignment
        // scope of a request with its own resolvers first; these are class names, never closures.
        'tenants' => ['resolvers' => []],

        'scopes' => ['resolvers' => []],

    ],

    /*
    |--------------------------------------------------------------------------
    | Laravel Gate
    |--------------------------------------------------------------------------
    |
    | With enabled set to false the package does not register its Gate::before
    | callback: @can, can() and Gate::allows() no longer see panel permissions.
    | AzGuard::check() and the azguard.can middleware keep working.
    |
    */

    'gate' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Decision sets
    |--------------------------------------------------------------------------
    |
    | decideMany() reads the grants of all its subjects in one database
    | snapshot, so its decisions match one state. max_subjects caps the
    | distinct subjects of one set; a larger set throws
    | DecisionSetTooLargeException instead of being split silently.
    |
    */

    'decision_sets' => [
        'max_subjects' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    |
    | prune_expired is how often expired grants are deleted: the name of a
    | Laravel scheduler frequency method without arguments (hourly, daily,
    | weekly), a cron expression, or null to register no pruning.
    |
    */

    'schedule' => [
        'enabled' => true,
        'prune_expired' => 'daily',
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    |
    | The build id names the deployed code and configuration: cached panel data
    | of another build is never used. Set it on every deployment, for example
    | to the commit hash. When it is empty the package derives an id from the
    | files of the panel providers, which does not follow other code.
    |
    | azguard:catalog:cache writes the static catalogs of all panels to the
    | cache path (bootstrap/cache/azguard.php when it is null); a panel uses
    | the file only when it was written by the same build for the same panel.
    |
    */

    // Shared permission-set entries require a stable application/environment namespace and a secret of at least
    // 32 bytes. With no dedicated key the Laravel APP_KEY is used. Keep secrets out of cache and logs.
    // Rotate by changing key_id and signing_key, then allow the old id in previous_keys as
    // ['old-id' => ['key' => 'old-secret', 'valid_until' => '2026-01-01T00:00:00.000000Z']].
    // Remove previous keys after that bounded rollout window. Source revision fencing still governs freshness.
    'cache' => [
        // LRU limits per request or job, each between 1 and 1024.
        'max_memo_entries' => 1024,
        'max_state_entries' => 1024,
        'namespace' => env('AZGUARD_CACHE_NAMESPACE'),
        'signing_key' => env('AZGUARD_CACHE_SIGNING_KEY'),
        'key_id' => env('AZGUARD_CACHE_KEY_ID', 'active'),
        'previous_keys' => [],
        'salt_provider' => null,
    ],

    'catalog' => [
        'build_id' => env('AZGUARD_BUILD_ID'),
        'cache_path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Where grants live. connection null is the default database connection;
    | a dedicated connection keeps authorization reads out of application
    | transactions. host_keys is the key type of subjects and resources
    | (string, bigint, uuid or ulid); a storage without it takes ids.host_keys.
    |
    */

    /** @packman-pattern-properties ^[a-z][a-z0-9_-]{0,63}$ */
    'storages' => [
        'default' => [
            'connection' => env('AZGUARD_DB_CONNECTION'),
            'connection_resolver' => null,
            'transaction_initializer' => null,
            'table_prefix' => 'azg_',
            'host_keys' => null,
        ],
    ],

    'ids' => ['host_keys' => 'string'],

    /*
    |--------------------------------------------------------------------------
    | Schema
    |--------------------------------------------------------------------------
    |
    | Packman migration scope for AzGuard storage tables (`central` by default).
    | Set to `tenant` when grants are provisioned per tenant schema or database
    | rather than on the central database connection.
    |
    */

    'schema' => [
        'scope' => 'central',
    ],

    /*
    |--------------------------------------------------------------------------
    | Named sources
    |--------------------------------------------------------------------------
    |
    | Parameters passed to a source when a panel names it in permissions([...]).
    | The name is registered with #[AsSource] or AzGuard::sources()->extend().
    | A name without an entry is created with an empty array.
    |
    */

    'sources' => [
        // 'ldap' => ['group_attribute' => 'memberOf'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Discovery
    |--------------------------------------------------------------------------
    |
    | Folder names, relative to a panel provider or a discover() directory.
    | Permissions and policies must be different directories, and neither may
    | sit inside the other. Shared is the sibling of a panel directory: it is
    | not a panel, and only its Sources/ classes that carry #[AsSource] are
    | registered.
    |
    */

    'discovery' => [
        'permissions' => 'Permissions',
        'policies' => 'Policies',
        'roles' => 'Roles',
        'scopes' => 'Scopes',
        'abilities' => 'Abilities',
        'queries' => 'Queries',
        'shared' => 'Shared',
    ],

    // Optional generator settings; accepted even when the DevTools package is absent.
    'scaffold' => [
        'namespace' => 'App\\Guards',
        'path' => 'app/Guards',
    ],

];
