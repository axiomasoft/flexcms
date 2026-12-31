<?php

declare(strict_types=1);

namespace Flex\Site\Contracts;

interface SiteChannelValidator
{
    /**
     * @param  array<string, mixed>  $topology
     * @return array<string, mixed>
     */
    public function validate(object $site, array $topology): array;
}
