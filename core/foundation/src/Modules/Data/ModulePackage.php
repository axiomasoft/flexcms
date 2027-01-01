<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Data;

use Flex\Foundation\Modules\Enums\DiscoverySource;
use Packman\Modules\Contracts\Definition\ModuleDefinition;

/** Composer metadata shared by the runtime and offline compilers. */
final readonly class ModulePackage
{
    /** @param class-string<ModuleDefinition> $class */
    public function __construct(
        public string $name,
        public string $class,
        public DiscoverySource $source,
        public string $version,
    ) {}
}
