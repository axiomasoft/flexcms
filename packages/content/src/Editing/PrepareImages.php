<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Documents\RevisionKey;

/** Host supplies W1 grant receipts for the immutable revision selected for publication. */
interface PrepareImages
{
    /** @return list<object> */
    public function handle(ExecutionContext $site, Principal $viewer, RevisionKey $key): array;
}
