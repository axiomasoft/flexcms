<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Enums;

enum FieldVisibility: string
{
    case Public = 'public';
    case Internal = 'internal';
    case AdminOnly = 'admin_only';
    case Secret = 'secret';

    public function isVisibleToGuest(): bool
    {
        return $this === self::Public;
    }

    public function isVisibleInAdmin(): bool
    {
        return $this !== self::Secret;
    }
}
