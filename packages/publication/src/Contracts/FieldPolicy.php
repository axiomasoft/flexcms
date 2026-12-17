<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Live per-request field visibility policy (C2/C6/J5).
 * Evaluated on EVERY read (including warm structure cache hits) so newly closed fields
 * disappear immediately from DTO, Blade HTML, and HTTP JSON.
 */
interface FieldPolicy
{
    /**
     * @return list<string> Field names currently closed/hidden for the given viewer and block type.
     */
    public function closedFields(SiteScope $scope, Viewer $viewer, string $blockType): array;

    public function policyVersion(SiteScope $scope, Viewer $viewer): string;
}
