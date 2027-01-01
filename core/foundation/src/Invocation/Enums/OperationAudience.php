<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Enums;

/** Controls discovery. Both audiences require authorization for dispatch. */
enum OperationAudience: string
{
    case Public = 'public';
    case Admin = 'admin';
}
