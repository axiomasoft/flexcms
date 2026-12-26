<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin\Contracts;

/**
 * Declares the FlexCMS `sit.node` right required to access a Filament page or widget.
 */
interface RequiresSiteRight
{
    public static function siteRight(): string;
}
