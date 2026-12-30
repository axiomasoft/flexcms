<?php

declare(strict_types=1);

namespace FlexStore\Core\Contracts;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Data\OfferSelection;

interface OfferSource
{
    /** @return list<string> Public aliases only. */
    public function select(ExecutionContext $context, Principal $principal, OfferSelection $selection): array;
}
