<?php

declare(strict_types=1);

namespace Flex\Content\Editing;

use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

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
