<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Verifies that a media file UUID has approved usage for the exact ExecutionContext (installation, site, locale).
 * Fail-closed: PointRows rejects any photo attachment unless approved by a registered verifier.
 */
interface PhotoUsageVerifier
{
    public function isApproved(ExecutionContext $scope, string $fileRef): bool;
}
