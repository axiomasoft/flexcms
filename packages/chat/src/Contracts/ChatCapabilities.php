<?php

declare(strict_types=1);

namespace Flex\Chat\Contracts;

use Flex\Chat\Data\ChatCapabilityReport;

interface ChatCapabilities
{
    public function report(): ChatCapabilityReport;
}
