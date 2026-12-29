<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Contracts;

use FlexCMS\Sites\SiteScope;

/**
 * Verifies that a media file UUID has approved usage for the exact SiteScope (installation, site, locale).
 * Fail-closed: PointRows rejects any photo attachment unless approved by a registered verifier.
 */
interface PhotoUsageVerifier
{
    public function isApproved(SiteScope $scope, string $fileRef): bool;
}
