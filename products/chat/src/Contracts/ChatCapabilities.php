<?php

declare(strict_types=1);

namespace FlexChat\Contracts;

use FlexChat\Data\ChatCapabilityReport;

interface ChatCapabilities
{
    public function report(): ChatCapabilityReport;
}
