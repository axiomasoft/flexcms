<?php

declare(strict_types=1);

namespace CoreX\Media\Enums;

enum AssetVisibility: string
{
    case Public = 'public';
    case Protected = 'protected';
    case Private = 'private';
}
