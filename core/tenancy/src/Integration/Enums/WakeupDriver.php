<?php

declare(strict_types=1);

namespace Flex\Tenancy\Integration\Enums;

enum WakeupDriver: string
{
    case LocalSweep = 'local_sweep';
    case RootRegistry = 'root_registry';
}
