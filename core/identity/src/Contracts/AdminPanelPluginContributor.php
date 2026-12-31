<?php

declare(strict_types=1);

namespace Flex\Identity\Contracts;

use AzGuard\Contracts\Plugins\Plugin;

interface AdminPanelPluginContributor
{
    /** @return list<Plugin> */
    public function plugins(): array;
}
