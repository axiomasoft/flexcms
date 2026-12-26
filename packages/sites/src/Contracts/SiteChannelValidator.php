<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

/**
 * Validates optional site channel metadata from control topology when an owning
 * module (such as Storefront/commerce) is enabled.
 */
interface SiteChannelValidator
{
    /**
     * @param  array<string, mixed>  $topology
     * @return ?array<string, mixed>
     */
    public function validate(object $site, array $topology): ?array;
}
