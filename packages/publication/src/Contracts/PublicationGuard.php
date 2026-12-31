<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;

/**
 * Composable guard invoked inside Publication's commit transaction before
 * advancing `pub_release_heads`.
 */
interface PublicationGuard
{
    /** @throws PublicationException */
    public function assertCanAdvance(object $scope, ExpectedHead $expected, Manifest $manifest): void;
}
