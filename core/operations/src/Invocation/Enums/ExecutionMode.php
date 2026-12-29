<?php

declare(strict_types=1);

namespace CoreX\Operations\Invocation\Enums;

enum ExecutionMode: string
{
    case Full = 'full';
    case LocalFastRead = 'local_fast_read';
}
