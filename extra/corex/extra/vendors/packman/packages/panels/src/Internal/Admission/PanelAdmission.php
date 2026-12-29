<?php

declare(strict_types=1);

namespace Packman\Panels\Internal\Admission;

use Override;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Data\Admission\AdmissionResult;
use Packman\Panels\Enums\Admission\AssignmentScopeMode;

/**
 * Evaluates entry admission into a panel shell, including tenant requirement, role holding,
 * graceful scoped navigation (allowing global shell access when an eligible child scope holds a role),
 * and panel entry permission checks.
 */
#[Internal]
final readonly class PanelAdmission implements PanelAdmitter
{
    public function __construct(private PanelAdmissionGate $gate) {}

    #[Override]
    public function admit(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): ?AdmissionResult {
        if (! $panel->accepts($subject)) {
            return null;
        }

        $tenantId = $tenant->id();

        if (! $panel->tenantMode()->accepts($tenantId)) {
            return null;
        }

        if (($scopeType === null) !== ($scopeId === null)) {
            return null;
        }

        if ($scopeType !== null) {
            $scopeIdStr = (string) $scopeId;

            if (
                $scopeType === ''
                || $scopeIdStr === ''
                || $scopeType !== trim($scopeType)
                || $scopeIdStr !== trim($scopeIdStr)
                || preg_match('/[\x00-\x1F\x7F]/', $scopeType) === 1
                || preg_match('/[\x00-\x1F\x7F]/', $scopeIdStr) === 1
            ) {
                return null;
            }
        }

        if ($panel->scopeMode() === AssignmentScopeMode::None) {
            if ($scopeType !== null) {
                return null;
            }
        } elseif ($panel->scopeTypes() === []) {
            return null;
        }

        if ($panel->scopeMode() === AssignmentScopeMode::Required && $scopeType === null) {
            return null;
        }

        if ($scopeType !== null && ! in_array($scopeType, $panel->scopeTypes(), true)) {
            return null;
        }

        // A host can supply a live scope. All gate calls must see the same key.
        $source = $tenant;
        $tenant = $source instanceof ScopeRef ? $source : new ScopeRef($tenantId);

        if (! $this->gate->isMember($panel, $subject, $tenant, $scopeType, $scopeId)) {
            return null;
        }

        $scopedWitness = false;

        if (! $this->gate->hasRole($panel, $subject, $tenant, $scopeType, $scopeId)) {
            if (! $this->hasGracefulChildRole($panel, $subject, $tenant, $scopeType, $scopeId)) {
                return null;
            }

            $scopedWitness = true;
        }

        $entry = $panel->entry();

        if ($entry !== null && ! $this->gate->allowsEntry($panel, $subject, $tenant, $entry, $scopeType, $scopeId)) {
            return null;
        }

        if ($source->id() !== $tenantId) {
            return null;
        }

        return new AdmissionResult(
            tenant: $tenant,
            scopeType: $scopeType,
            scopeId: $scopeId,
            scopedWitness: $scopedWitness,
        );
    }

    private function hasGracefulChildRole(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType,
        ?string $scopeId,
    ): bool {
        if ($panel->scopeMode() !== AssignmentScopeMode::Inherit || $scopeType !== null || $scopeId !== null) {
            return false;
        }

        foreach ($panel->scopeTypes() as $type) {
            foreach ($this->gate->childScopesWithRole($panel, $subject, $tenant, $type) as $candidateId) {
                if (
                    $this->gate->isMember($panel, $subject, $tenant, $type, $candidateId)
                    && $this->gate->hasRole($panel, $subject, $tenant, $type, $candidateId)
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
