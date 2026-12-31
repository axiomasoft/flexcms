<?php

declare(strict_types=1);

namespace Flex\Dam\Enums;

enum AssetVisibility: string
{
    case Public = 'public';
    case Protected = 'protected';
    case Private = 'private';
}
