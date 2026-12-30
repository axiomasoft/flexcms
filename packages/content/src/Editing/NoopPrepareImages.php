<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use CoreX\Context\Contracts\Principal;
use CoreX\Context\ExecutionContext;
use FlexCMS\Content\Documents\RevisionKey;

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
