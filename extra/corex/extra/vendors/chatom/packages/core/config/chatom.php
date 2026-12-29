<?php

declare(strict_types=1);

return [
    'push' => [
        'delivery_mode' => env('CHATOM_PUSH_DELIVERY_MODE', 'durable'),
        'destination_revisions' => [],
    ],
    'wire' => ['app_id' => env('CHATOM_WIRE_APP_ID')],

    // Explicit acceptance of unsafe settings in production.
    'unsafe' => [
        'allow_in_production' => env('CHATOM_ALLOW_UNSAFE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP routing
    |--------------------------------------------------------------------------
    */
    'route' => [
        'core_enabled' => true,
        'disabled_groups' => [],
        // Disable all core and plugin REST routes for a headless host.
        'enabled' => env('CHATOM_ROUTES', true),
        'prefix' => env('CHATOM_ROUTE_PREFIX', 'api/v1/chatom'),
        'middleware' => ['api'],
        // Optional endpoint groups to expose: 'presence' (heartbeat, online), 'typing', 'search'. Default: none.
        'endpoints' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Realtime broadcasting
    |--------------------------------------------------------------------------
    | The echo and redis broadcast drivers ship with the package; `drivers.broadcast` picks one.
    */
    'broadcasting' => [
        'max_payload_bytes' => env('CHATOM_BROADCAST_MAX_PAYLOAD_BYTES', 8192),
        'redis_connection' => null,
        'echo_connection' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Actor types and request authentication
    |--------------------------------------------------------------------------
    | Each provider owns one stable actor type. The built-in `user` provider uses
    | the configured model and Laravel's authenticated user. Applications may add
    | providers for bots or other actor tables; ids may overlap across types.
    */
    'actors' => [
        'providers' => [],
        'user_model' => env('CHATOM_USER_MODEL'),
        'guard' => null,
        'include_default_user_provider' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Base (default-space) table names — shared schema
    |--------------------------------------------------------------------------
    | Keyed by logical table name (plural), e.g. 'channels' => 'chat_channels'.
    | Unlisted tables keep the chatom_ prefix (chatom_channels). Spaces set their own names.
    */
    'table_names' => [],

    /*
    |--------------------------------------------------------------------------
    | Default-space Eloquent models — swappable per entity
    |--------------------------------------------------------------------------
    | Relations resolve the related class through this map, so an application
    | may extend/replace a model without forking the package. Keyed by singular
    | entity (not table name). List only the entities you replace, e.g.
    | 'message' => App\Models\ChatMessage::class;
    | unlisted entities keep the package's built-in models.
    */
    'models' => [
    ],

    /*
    |--------------------------------------------------------------------------
    | Primary key strategy (default; per-space override at generation time)
    |--------------------------------------------------------------------------
    | uuid7 (recommended, time-sortable) | ulid | bigint
    */
    'ids' => [
        'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Swappable drivers (resolved by ChatManager)
    |--------------------------------------------------------------------------
    */
    'drivers' => [
        'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis, else null
        'storage' => env('CHATOM_STORAGE', 'null'),         // flysystem (attachments module), else null
        'push' => env('CHATOM_PUSH', 'null'),               // null until a push driver is extended
        'search' => env('CHATOM_SEARCH', 'null'),           // database, else null
        'presence' => env('CHATOM_PRESENCE', 'array'),      // cache|redis, else array
    ],

    /*
    |--------------------------------------------------------------------------
    | Ephemeral presence / typing (PresenceStore TTL, seconds)
    |--------------------------------------------------------------------------
    */
    'presence' => [
        'heartbeat_ttl' => 30,
        'typing_ttl' => 5,
        'redis_connection' => null,
        'cache_store' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cursor pagination bounds
    |--------------------------------------------------------------------------
    */
    'pagination' => [
        'default_limit' => 50,
        'max_limit' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Spaces — list of ChatSpaceProvider FQCN (config-cache safe)
    |--------------------------------------------------------------------------
    | Compiled at boot by ConfigurationCompiler into an immutable
    | RuntimeDefinitions snapshot. Closures are forbidden here: they cannot
    | survive `php artisan config:cache`.
    */
    'spaces' => [],

    // ChatSpaceProvider FQCN of the default space; null keeps the built-in provider.
    'default_space' => null,

    /*
    |--------------------------------------------------------------------------
    | Generated per-space migrations
    |--------------------------------------------------------------------------
    | Output directory for SchemaMigrationFiles. Null resolves to the app's
    | database/migrations at generation time.
    */
    'migrations' => [
        'path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | extra_data jsonb escape hatch (global default; per-space toggleable)
    |--------------------------------------------------------------------------
    */
    'extra_data' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Message body normalisation + document bounds
    |--------------------------------------------------------------------------
    | max_length: maximum derived-plaintext body length enforced by
    |   ValidateLength. Ranges and unsafe_unbounded: docs/reference/config-schema.md.
    | max_nodes: hard ceiling on the number of nodes a `content` document may
    |   contain. ValidateContent rejects (content_invalid:too_many_nodes) BEFORE
    |   the deep walk to bound traversal cost (DoS guard); always positive.
    | max_content_bytes: hard ceiling on the serialized (JSON-encoded) `content`
    |   size in bytes. ValidateContent rejects (content_invalid:content_too_large)
    |   before traversal, and SendMessageRequest applies a matching `max` rule at
    |   the HTTP edge so oversized bodies are turned away early; always positive.
    | max_depth: hard ceiling on the NESTING depth of the `content` tree. The
    |   DocumentValidator rejects (content_invalid:max_depth_exceeded) once the
    |   walk descends past this many levels — mirrors the frontend cap so a
    |   deeply-nested-but-small doc can't pass the server yet break the client; 0
    |   disables.
    */
    'messages' => [
        'unsafe_unbounded' => false,
        'max_length' => 4000,
        'max_nodes' => 5000,
        'max_content_bytes' => 65536,
        'max_depth' => 64,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cheap synchronous content filtering (ApplyContentFilters pipe)
    |--------------------------------------------------------------------------
    | A case-insensitive substring blocklist; empty = no-op. Heavier automod is
    | a driver concern, not a config flag.
    */
    'content_filters' => [
        'blocklist' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel types — OVERRIDE / EXTEND surface
    |--------------------------------------------------------------------------
    | A channel type is the behaviour/policy axis, strictly separate from a
    | space (storage/isolation). The three built-in presets — messaging, team and
    | support — are the TYPED source of truth in Chatom\Channels\Internal\ChannelTypePresets,
    | with grant matrices derived from the ChannelAction and MemberRole enums (no
    | magic strings, so an enum-case rename propagates). They need NOT be repeated
    | here.
    |
    | This map is where an application OVERRIDES a built-in preset or ADDS a custom
    | type. A key matching a built-in (messaging|team|support) replaces that preset
    | wholesale; a new key registers a new type. Arrays only, so the config stays
    | config-cache safe; each entry is hydrated via ChannelTypeDefinition::fromArray.
    | Grant keys are MemberRole values; grant values are ChannelAction values or
    | the actions an enabled plugin registers (e.g. the forum's create_topic).
    |
    | Example — raise the support slow-mode floor and register a custom type:
    |
    | 'support' => [
    |     'typing_events' => true,
    |     'read_events' => true,
    |     'reactions' => false,
    |     'threads' => false,
    |     'attachments' => true,
    |     'slow_mode_seconds' => 15,
    |     'grants' => [
    |         'owner' => ['send_message', 'edit_own_message', 'delete_own_message',
    |             'delete_any_message', 'add_members', 'remove_members',
    |             'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
    |         'moderator' => ['send_message', 'delete_any_message', 'mute_members'],
    |         'member' => ['send_message'],
    |         'guest' => ['send_message'],
    |     ],
    | ],
    | 'announcement' => [
    |     'reactions' => false,
    |     'attachments' => false,
    |     'grants' => [
    |         'owner' => ['send_message', 'update_channel', 'pin_message'],
    |         'member' => ['add_reaction'],
    |     ],
    | ],
    */
    'channel_types' => [],

    /*
    |--------------------------------------------------------------------------
    | Plugins
    |--------------------------------------------------------------------------
    | Installed plugins register themselves (Plugins::add). List plugin ids here
    | to leave them out of the plugin graph. A change recompiles the plugin
    | graph even when the definitions are cached.
    */
    'plugins' => [
        'disabled' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Operations — telemetry and audit recorders
    |--------------------------------------------------------------------------
    | Config-cache safe FQCN swap; null keeps the built-in recorder. The core
    | default signal recorder is no-op; audit persists privacy-safe rows on the
    | application connection.
    */
    'operations' => [
        'signal_recorder' => null,
        'audit_recorder' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit intents
    |--------------------------------------------------------------------------
    */
    'audit' => [
        'enabled' => true,
        'destination' => 'core.database',
    ],

    /*
    |--------------------------------------------------------------------------
    | External search projection
    |--------------------------------------------------------------------------
    */
    'search_projection' => [
        'destination' => null,
        'generation' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy — the host's tenancy library
    |--------------------------------------------------------------------------
    | Config-cache safe FQCN of a Chatom\Spaces\Contracts\TenantContext that
    | reports the tenant your tenancy library (stancl, spatie or your own) has
    | already initialized; null keeps the built-in no-tenancy context. Chatom
    | keeps the cache keys, realtime channel names and queued jobs of tenants
    | apart; switching the tenant and its database stays your library's job.
    */
    'tenancy' => [
        'context' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP — the space of a request
    |--------------------------------------------------------------------------
    | Config-cache safe FQCN of a Chatom\Spaces\Contracts\SpaceSelector that
    | picks the space of a request (a route parameter, a subdomain, a header);
    | null keeps the built-in `space` input. An unknown space answers 404.
    */
    'http' => [
        'space_selector' => null,
    ],

];
