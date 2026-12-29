<?php

declare(strict_types=1);

namespace CoreX\Chat\Contracts;

use CoreX\Chat\Data\ChatCapabilityReport;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface ChatCapabilities
{
    public function report(): ChatCapabilityReport;
}
