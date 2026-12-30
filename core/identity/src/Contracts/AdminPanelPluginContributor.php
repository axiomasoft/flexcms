<?php

declare(strict_types=1);

namespace FlexCMS\Identity\Contracts;

use AzGuard\Contracts\Plugins\Plugin;

interface AdminPanelPluginContributor
{
    /** @return list<Plugin> */
    public function plugins(): array;
}
