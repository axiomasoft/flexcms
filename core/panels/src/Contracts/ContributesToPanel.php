<?php

declare(strict_types=1);

namespace Flex\Panels\Contracts;

use Flex\Panels\Data\PanelContribution;

interface ContributesToPanel
{
    public static function contribution(): PanelContribution;
}
