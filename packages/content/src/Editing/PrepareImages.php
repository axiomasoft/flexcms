<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;

/** Host supplies W1 grant receipts for the immutable revision selected for publication. */
interface PrepareImages
{
    /** @return list<object> */
    public function handle(ExecutionContext $site, Principal $viewer, RevisionKey $key): array;
}
