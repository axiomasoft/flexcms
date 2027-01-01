<?php

declare(strict_types=1);

namespace Flex\Extensions\Contracts;

use Flex\Foundation\Context\ExecutionContext;

/** Pins the publication generation affected by a disable confirmation. */
interface PublicationHeadReader
{
    public function currentGeneration(ExecutionContext $site): ?int;
}
