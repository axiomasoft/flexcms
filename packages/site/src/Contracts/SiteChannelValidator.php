<?php

declare(strict_types=1);

namespace Flex\Site\Contracts;

use Flex\Foundation\Context\ExecutionContext;

interface SiteChannelValidator
{
    /**
     * @param  array<string, mixed>  $topology
     * @return array<string, mixed>
     */
    public function validate(ExecutionContext $site, array $topology): array;
}
