<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/** Host supplies W1 grant receipts for the immutable revision selected for publication. */
interface PrepareImages
{
    /** @return list<object> */
    public function handle(SiteScope $site, Viewer $viewer, RevisionKey $key): array;
}
