<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Enums;

enum OperationAudience: string
{
    case Public = 'public';
    case Admin = 'admin';
}
