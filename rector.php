<?php

declare(strict_types=1);

use Packman\DevTools\Rector\PackmanRectorSet;
use Rector\Config\RectorConfig;

return static function (RectorConfig $rectorConfig): void {
    $rectorConfig->paths([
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
        __DIR__.'/bench/src',
        __DIR__.'/tests/Arch',
        __DIR__.'/tests/Feature/Filament',
        __DIR__.'/tests/Feature/Modules',
        __DIR__.'/tests/Feature/Schema/SchemaGroupExecutorTest.php',
        __DIR__.'/tests/Feature/Schema/TransactionalDdlRollbackTest.php',
        __DIR__.'/tests/Feature/Performance',
        __DIR__.'/tests/Feature/Templates',
        __DIR__.'/tests/Unit',
        __DIR__.'/tools/qa',
    ]);

    PackmanRectorSet::configure($rectorConfig, [
        __DIR__.'/*/database/migrations/*',
        __DIR__.'/core/*/database/migrations/*',
        __DIR__.'/packages/*/database/migrations/*',
        __DIR__.'/tools/release/module/migrations/*',
        __DIR__.'/*/tests/Fixtures/*',
        __DIR__.'/core/*/tests/Fixtures/*',
        __DIR__.'/packages/*/tests/Fixtures/*',
        __DIR__.'/tests/Fixtures/*',
        __DIR__.'/tests/Feature/Schema/Fixtures/*',
        __DIR__.'/*/Generated/*',
        __DIR__.'/packages/*/src/Generated/*',
        __DIR__.'/build/*',
        __DIR__.'/vendor/*',
    ]);

    $rectorConfig->parallel();
    $rectorConfig->cacheDirectory(__DIR__.'/build/rector');
};
