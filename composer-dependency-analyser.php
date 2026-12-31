<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration;

return $config
    ->addPathsToScan([
        __DIR__.'/app',
        __DIR__.'/core/access/src',
        __DIR__.'/core/admin-kit/src',
        __DIR__.'/core/foundation/src/Context/ExecutionContext.php',
        __DIR__.'/core/foundation/src/Context/TenantDatabaseProfile.php',
        __DIR__.'/core/foundation/src/Modules',
        __DIR__.'/core/foundation/src/Settings/CascadeSettingsStore.php',
        __DIR__.'/core/foundation/src/Settings/SettingsSchemaRegistry.php',
        __DIR__.'/core/foundation/src/Settings/SettingsSecretCipher.php',
        __DIR__.'/core/foundation/src/Settings/Console/RotateSettingsSecretsCommand.php',
        __DIR__.'/core/foundation/src/Settings/Exceptions/SettingSecretDowngradeException.php',
        __DIR__.'/core/foundation/src/Settings/Exceptions/SettingVersionConflictException.php',
        __DIR__.'/core/custom-fields/src/Schemas/JsonSchemaExporter.php',
        __DIR__.'/core/import-export/src/Data/FieldVisibilityProfile.php',
        __DIR__.'/core/dam/src/Console',
        __DIR__.'/core/dam/src/Contracts/AssetManager.php',
        __DIR__.'/core/dam/src/Dam',
        __DIR__.'/core/dam/src/Gc',
        __DIR__.'/core/dam/src/MediaServiceProvider.php',
        __DIR__.'/core/dam/src/Processing',
        __DIR__.'/core/dam/src/Revocation',
        __DIR__.'/core/dam/src/Security',
        __DIR__.'/core/operations/src/Invocation',
        __DIR__.'/core/operations/src/OperationBus.php',
        __DIR__.'/core/operations/src/Bus',
        __DIR__.'/core/operations/src/Exceptions',
        __DIR__.'/core/runtime/src',
        __DIR__.'/core/kernel/src',
        __DIR__.'/core/outbox/src',
        __DIR__.'/core/panels/src',
        __DIR__.'/core/schema/src',
        __DIR__.'/core/sdk/src',
        __DIR__.'/core/wire/src',
        __DIR__.'/core/tools/src/Attributes',
        __DIR__.'/core/tools/src/Contracts',
        __DIR__.'/core/tools/src/Internal/AiAgentPolicyGuard.php',
        __DIR__.'/core/tools/src/Mcp/McpServer.php',
        __DIR__.'/core/tools/src/Mcp/Laravel/ElicitationUrlIssuer.php',
        __DIR__.'/core/webhooks/src/Internal/WebhookCircuitBreaker.php',
        __DIR__.'/core/workflow/src/Approvals',
        __DIR__.'/bootstrapper/src',
        __DIR__.'/packages/blocks/src',
        __DIR__.'/packages/blocks/blocks',
        __DIR__.'/packages/bundle/src',
        __DIR__.'/packages/content/src',
        __DIR__.'/core/extensions/src',
        __DIR__.'/core/extensions/blocks',
        __DIR__.'/core/identity/src',
        __DIR__.'/core/setup/src',
        __DIR__.'/core/system/src',
        __DIR__.'/core/trust/src',
        __DIR__.'/packages/forms/src',
        __DIR__.'/packages/forms/blocks',
        __DIR__.'/packages/media/src',
        __DIR__.'/packages/migrate/src',
        __DIR__.'/packages/publication/src',
        __DIR__.'/packages/render/src',
        __DIR__.'/packages/seo/src',
        __DIR__.'/packages/site/src',
        __DIR__.'/products/chat/src',
        __DIR__.'/products/chat/blocks',
        __DIR__.'/products/store/core/src',
        __DIR__.'/products/store/cms-bridge/src',
        __DIR__.'/products/store/cms-bridge/blocks',
        __DIR__.'/products/store/promotions/src',
        __DIR__.'/products/store/b2b/src',
        __DIR__.'/products/store/subscriptions/src',
        __DIR__.'/products/store/stored-value/src',
        __DIR__.'/tools/release',
    ], isDev: false)
    ->addPathsToScan([
        __DIR__.'/bench/src',
        __DIR__.'/core/testing/src',
        __DIR__.'/tools/release/tests',
        __DIR__.'/tests',
    ], isDev: true)
    ->addPathRegexToExclude('#/database/migrations/#')
    ->addPathRegexToExclude('#/migrations/#')
    ->addPathRegexToExclude('#/Fixtures/#')
    ->addPathRegexToExclude('#/Generated/#')
    ->addPathRegexToExclude('#/blocks/[^/]+/tests/#')
    ->addPathRegexToExclude('#^'.preg_quote(__DIR__.'/build/', '#').'#')
    ->ignoreErrorsOnExtensions([
        'ext-bcmath',
    ], [ErrorType::UNUSED_DEPENDENCY])
    // Standard PHP extensions bundled in the runtime / base image.
    ->ignoreErrorsOnExtensions([
        'ext-ctype',
        'ext-dom',
        'ext-filter',
        'ext-libxml',
        'ext-pdo',
        'ext-posix',
        'ext-simplexml',
        'ext-tokenizer',
        'ext-uri',
        'ext-zend-opcache',
    ], [ErrorType::SHADOW_DEPENDENCY])
    // Sub-packages bundled by meta-packages filament/filament and laravel/framework.
    ->ignoreErrorsOnPackages([
        'brick/math',
        'filament/actions',
        'filament/forms',
        'filament/notifications',
        'filament/schemas',
        'filament/support',
        'filament/tables',
        'filament/widgets',
        'nikic/php-parser',
        'opis/json-schema',
        'psr/clock',
        'psr/log',
        'ramsey/uuid',
        'symfony/console',
        'symfony/http-foundation',
        'symfony/http-kernel',
        'symfony/process',
    ], [ErrorType::SHADOW_DEPENDENCY])
    // Runtime-only embedded suite packages and optional Store addons wired via module manifests.
    ->ignoreErrorsOnPackages([
        'flexstore/store-b2b',
        'flexstore/store-promotions',
        'flexstore/store-stored-value',
        'flexstore/store-subscriptions',
    ], [ErrorType::UNUSED_DEPENDENCY])
    // Optional test-guard hooks guarded by class_exists() in runtime bootstrap.
    ->ignoreErrorsOnPaths([
        __DIR__.'/core/runtime/src/Bootstrap/AppBootstrap.php',
        __DIR__.'/core/runtime/src/Http/CellBootstrap.php',
    ], [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // Core packages awaiting host wiring.
    ->ignoreErrorsOnPackages([
        'flexcms/import-export',
        'flexcms/scheduler',
    ], [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Optional brick/money, Meilisearch SDK, and ext-redis adapters (suggested via composer.json, absent in offline builds).
    ->ignoreErrorsOnPaths([
        __DIR__.'/core/intl/src',
        __DIR__.'/core/search-meilisearch/src/Internal/MeilisearchIndexAdapter.php',
        __DIR__.'/core/search-meilisearch/src/Laravel/MeilisearchDriverFactory.php',
        __DIR__.'/core/wire/src/Signing/RedisNonceReplayStore.php',
        __DIR__.'/core/outbox/src/DirtySet/PhpRedisDirtySetClient.php',
    ], [ErrorType::UNKNOWN_CLASS])
    // Non-PSR-4 release/test fixture helpers loaded explicitly at runtime by CLI/test suites.
    ->ignoreErrorsOnPaths([
        __DIR__.'/tests',
    ], [ErrorType::UNKNOWN_CLASS])
    ->ignoreErrorsOnPaths([
        __DIR__.'/tools/release/build-theme-tokens.php',
        __DIR__.'/tools/release/compile-blocks.php',
        __DIR__.'/tools/release/module.php',
        __DIR__.'/tools/release/preflight.php',
        __DIR__.'/tools/release/CompileProfile.php',
        __DIR__.'/tools/release/InspectBoot.php',
        __DIR__.'/tools/release/current.php',
        __DIR__.'/tools/release/prepare.php',
        __DIR__.'/tools/release/probe.php',
        __DIR__.'/tools/release/sign-test.php',
        __DIR__.'/tools/release/verify.php',
    ], [ErrorType::UNKNOWN_CLASS]);
