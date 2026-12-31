<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Enums;

enum ExecutionMode: string
{
    case Full = 'full';
    case LocalFastRead = 'local_fast_read';
}
