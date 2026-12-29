<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration;

return $config
    ->addPathsToScan([
        __DIR__.'/app',
        __DIR__.'/core/core/src/Modules',
        __DIR__.'/core/schema/src',
        __DIR__.'/installer/src',
        __DIR__.'/packages/chat/src',
        __DIR__.'/packages/chat/blocks',
        __DIR__.'/packages/content/src',
        __DIR__.'/packages/content/blocks',
        __DIR__.'/packages/delivery/src',
        __DIR__.'/packages/extensions/src',
        __DIR__.'/packages/extensions/blocks',
        __DIR__.'/packages/forms/src',
        __DIR__.'/packages/forms/blocks',
        __DIR__.'/packages/media-publication/src',
        __DIR__.'/packages/publication/src',
        __DIR__.'/packages/render/src',
        __DIR__.'/packages/sites/src',
        __DIR__.'/packages/storefront/src',
        __DIR__.'/packages/storefront/blocks',
        __DIR__.'/packages/studio-pickup/src',
        __DIR__.'/packages/studio-pickup/blocks',
        __DIR__.'/tools/release',
        __DIR__.'/tools/schema',
    ], isDev: false)
    ->addPathsToScan([
        __DIR__.'/bench/src',
        __DIR__.'/tools/release/tests',
        __DIR__.'/tests',
    ], isDev: true)
    ->addPathRegexToExclude('#/database/migrations/#')
    ->addPathRegexToExclude('#/migrations/#')
    ->addPathRegexToExclude('#/Fixtures/#')
    ->addPathRegexToExclude('#/Generated/#')
    ->addPathRegexToExclude('#^'.preg_quote(__DIR__.'/build/', '#').'#')
    ->ignoreErrorsOnExtensions([
        'ext-pdo_pgsql',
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
        'filament/actions',
        'filament/forms',
        'filament/notifications',
        'filament/support',
        'filament/tables',
        'filament/widgets',
        'nikic/php-parser',
        'ramsey/uuid',
        'symfony/console',
        'symfony/http-foundation',
        'symfony/http-kernel',
        'symfony/process',
    ], [ErrorType::SHADOW_DEPENDENCY])
    // Runtime-only embedded suite packages provided for full Chatom/CoreX panel integration.
    ->ignoreErrorsOnPackages([
        'chatom/attachments',
        'chatom/forum',
        'chatom/poll',
        'chatom/voice-message',
        'chatom/webhooks',
        'corex/panels',
    ], [ErrorType::UNUSED_DEPENDENCY])
    // Newly absorbed Tier-1 packages verified by tests/Unit/Core/ before P02-P08 host wiring.
    ->ignoreErrorsOnPackages([
        'corex/operations',
        'corex/scheduler',
        'corex/search',
        'corex/tools',
        'corex/workflow',
    ], [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Optional Meilisearch SDK classes (suggested via composer.json, absent in offline builds).
    ->ignoreErrorsOnPaths([
        __DIR__.'/core/search-meilisearch/src/Internal/MeilisearchIndexAdapter.php',
        __DIR__.'/core/search-meilisearch/src/Laravel/MeilisearchDriverFactory.php',
    ], [ErrorType::UNKNOWN_CLASS])
    // Non-PSR-4 release/test fixture helpers loaded explicitly at runtime by CLI/test suites.
    ->ignoreErrorsOnPaths([
        __DIR__.'/tests',
    ], [ErrorType::UNKNOWN_CLASS, ErrorType::UNKNOWN_FUNCTION])
    ->ignoreErrorsOnPaths([
        __DIR__.'/tools/release/build-theme-tokens.php',
        __DIR__.'/tools/release/compile-blocks.php',
        __DIR__.'/tools/release/module.php',
        __DIR__.'/tools/release/preflight.php',
        __DIR__.'/tools/schema/studio/usage.php',
    ], [ErrorType::UNKNOWN_CLASS]);
