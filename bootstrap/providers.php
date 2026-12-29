<?php

declare(strict_types=1);

use CoreX\CoreServiceProvider;
use CoreX\Modules\ModulesServiceProvider;
use CoreX\Schema\SchemaServiceProvider;
use FlexCMS\Extensions\ExtensionsServiceProvider;

return [
    CoreServiceProvider::class,
    ModulesServiceProvider::class,
    SchemaServiceProvider::class,
    ExtensionsServiceProvider::class,
];
