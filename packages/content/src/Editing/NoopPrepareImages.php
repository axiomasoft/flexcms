<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Default no-op image preparation hook when no media publisher overrides {@see PrepareImages}.
 */
final readonly class NoopPrepareImages implements PrepareImages
{
    /** @return list<object> */
    public function handle(ExecutionContext $site, Principal $viewer, RevisionKey $key): array
    {
        return [];
    }
}
