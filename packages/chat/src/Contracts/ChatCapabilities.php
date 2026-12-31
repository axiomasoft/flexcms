<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Contracts;

use FlexCMS\Chat\Data\ChatCapabilityReport;

interface ChatCapabilities
{
    public function report(): ChatCapabilityReport;
}
