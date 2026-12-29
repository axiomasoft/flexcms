<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Exceptions\PublicationException;

/**
 * Composable guard invoked inside Publication's commit transaction before
 * advancing `pub_release_heads`.
 */
interface PublicationGuard
{
    /** @throws PublicationException */
    public function assertCanAdvance(object $scope, ExpectedHead $expected, Manifest $manifest): void;
}
