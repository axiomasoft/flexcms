<?php

declare(strict_types=1);

namespace CoreX\Operations\Definition\Enums;

enum OperationAudience: string
{
    case Public = 'public';
    case Admin = 'admin';
}
