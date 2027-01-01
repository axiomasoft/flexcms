<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

/**
 * Declares contributions to existing panels. Provisioning a complete panel
 * remains the responsibility of Packman's WithPanels facet.
 */
interface WithPanelContributions
{
    /** @return list<class-string> */
    public function panelContributions(): array;
}
