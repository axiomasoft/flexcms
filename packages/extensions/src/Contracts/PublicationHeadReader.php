<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Contracts;

use FlexCMS\Sites\SiteScope;

/**
 * Narrow host-supplied reader exposing the active publication generation
 * without coupling `packages/extensions` to `packages/publication`.
 */
interface PublicationHeadReader
{
    public function currentGeneration(SiteScope $site): ?int;
}
