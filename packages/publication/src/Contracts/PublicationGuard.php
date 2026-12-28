<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\SiteScope;

/**
 * Composable guard invoked inside Publication's commit transaction before
 * advancing `pub_heads`, replacing subclassing of `Internal\GenerationRows`.
 */
interface PublicationGuard
{
    /** @throws PublicationException */
    public function assertCanAdvance(SiteScope $scope, ExpectedHead $expected, Manifest $manifest): void;
}
