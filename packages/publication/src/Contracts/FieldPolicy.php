<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Live per-request field visibility policy.
 * Evaluated on EVERY read (including warm structure cache hits) so newly closed fields
 * disappear immediately from DTO, Blade HTML, and HTTP JSON.
 */
interface FieldPolicy
{
    /**
     * @return list<string> Field names currently closed/hidden for the given viewer and block type.
     */
    public function closedFields(ExecutionContext $scope, Principal $viewer, string $blockType): array;

    public function policyVersion(ExecutionContext $scope, Principal $viewer): string;
}
