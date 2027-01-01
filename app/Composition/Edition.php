<?php

declare(strict_types=1);

namespace App\Composition;

enum Edition: string
{
    case PlatformCore = 'platform-core';
    case Cms = 'cms';
    case Agency = 'agency';

    public function includesCms(): bool
    {
        return $this !== self::PlatformCore;
    }
}
