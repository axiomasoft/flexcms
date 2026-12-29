<?php

declare(strict_types=1);

namespace CoreX\Panels\Contracts;

use CoreX\Panels\Data\PanelContribution;

interface ContributesToPanel
{
    public static function contribution(): PanelContribution;
}
