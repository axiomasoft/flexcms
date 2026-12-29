<?php

declare(strict_types=1);

namespace Packman\Panels\Internal\Admission;

use Override;
use Packman\Attributes\Internal;
use Packman\Panels\Contracts\Admission\PanelPolicyResolver;
use Packman\Panels\Data\Panel\PanelSlot;
use Packman\Panels\Data\Subjects\SubjectChain;

#[Internal]
final readonly class DenyAllPanelPolicyResolver implements PanelPolicyResolver
{
    #[Override]
    public function canView(SubjectChain $chain, string $panelKey, string $slotKey): bool
    {
        return false;
    }

    #[Override]
    public function canUpdate(SubjectChain $chain, string $panelKey, string $slotKey): bool
    {
        return false;
    }

    #[Override]
    public function editVersion(string $tenantId): string
    {
        return '0';
    }

    #[Override]
    public function findBinding(SubjectChain $chain, string $panelKey, string $slotKey): ?array
    {
        return null;
    }

    #[Override]
    public function resolveFields(SubjectChain $chain, PanelSlot $slot, string $panelKey): array
    {
        return [];
    }
}
