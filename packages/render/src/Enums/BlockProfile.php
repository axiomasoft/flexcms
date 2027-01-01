<?php

declare(strict_types=1);

namespace Flex\Render\Enums;

/** The rendering contract a block release targets, independent of the installed edition. */
enum BlockProfile: string
{
    case Cms = 'cms';
    case Store = 'store';
    case Studio = 'studio';
    case Agency = 'agency';
}
