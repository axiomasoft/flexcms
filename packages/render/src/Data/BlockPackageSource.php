<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use Packman\Modules\Data\Lifecycle\ModuleManifest;

/**
 * Links a Packman ModuleManifest with its declared package root and block namespace prefix.
 */
final readonly class BlockPackageSource
{
    public function __construct(
        public ModuleManifest $manifest,
        public string $root,
        public string $namespacePrefix,
    ) {}
}
