<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

use Packman\Modules\Data\Lifecycle\ModuleManifest;

/**
 * Declares contributions to existing panels. Provisioning a complete panel
 * remains the responsibility of Packman's WithPanels facet.
 */
interface WithPanelContributions
{
    public function manifest(): ModuleManifest;

    /** @return list<class-string> */
    public function panelContributions(): array;
}
