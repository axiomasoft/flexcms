<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Contracts;

use FlexCMS\Panels\Data\PanelContribution;

interface ContributesToPanel
{
    public static function contribution(): PanelContribution;
}
