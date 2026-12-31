<?php

declare(strict_types=1);

namespace Flex\Identity\Panels;

use Flex\Identity\Models\StaffUser;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use UnitEnum;

final readonly class StaffPanelAdmissionGate implements PanelAdmissionGate
{
    public function __construct(
        private ConfigRepository $config,
    ) {}

    public function isMember(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        return $this->admits($panel, $subject);
    }

    public function hasRole(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        return $this->admits($panel, $subject);
    }

    /** @return list<string> */
    public function childScopesWithRole(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        string $scopeType,
    ): array {
        return [];
    }

    public function allowsEntry(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        string|UnitEnum $permission,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        return $this->admits($panel, $subject);
    }

    private function admits(Panel $panel, object $subject): bool
    {
        if ($panel->id() !== 'admin' || ! $subject instanceof StaffUser || ! $subject->mayAct()) {
            return false;
        }

        $installationId = $this->config->get('flexcms.installation_id');
        if (is_string($installationId) && $installationId !== '' && $subject->installation_id !== $installationId) {
            return false;
        }

        return true;
    }
}
