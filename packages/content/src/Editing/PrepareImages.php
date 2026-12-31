<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/** Host supplies W1 grant receipts for the immutable revision selected for publication. */
interface PrepareImages
{
    /** @return list<object> */
    public function handle(ExecutionContext $site, Principal $viewer, RevisionKey $key): array;
}
