<?php

declare(strict_types=1);

namespace App\Composition;

enum Edition: string
{
    case PlatformCore = 'platform-core';
    case Cms = 'cms';
    case Agency = 'agency';
}
