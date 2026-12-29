<?php

declare(strict_types=1);

namespace Packman\Panels\Internal\Admission;

use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use UnitEnum;

#[Internal]
final readonly class TaggedPanelAdmissionGate implements PanelAdmissionGate
{
    public function __construct(private Application $app) {}

    /** @return list<PanelAdmissionGate> */
    private function gates(): array
    {
        $gates = [];

        foreach ($this->app->tagged(PanelAdmissionGate::class) as $gate) {
            if ($gate instanceof PanelAdmissionGate && $gate !== $this) {
                $gates[] = $gate;
            }
        }

        return $gates;
    }

    #[Override]
    public function isMember(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        $gates = $this->gates();

        if ($gates === []) {
            return false;
        }

        return array_all($gates, fn ($gate) => $gate->isMember($panel, $subject, $tenant, $scopeType, $scopeId));
    }

    #[Override]
    public function hasRole(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        $gates = $this->gates();

        if ($gates === []) {
            return false;
        }

        return array_all($gates, fn ($gate) => $gate->hasRole($panel, $subject, $tenant, $scopeType, $scopeId));
    }

    #[Override]
    public function childScopesWithRole(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        string $scopeType,
    ): array {
        $gates = $this->gates();

        if ($gates === []) {
            return [];
        }

        $intersection = null;

        foreach ($gates as $gate) {
            $scopes = $gate->childScopesWithRole($panel, $subject, $tenant, $scopeType);
            $intersection = $intersection === null
                ? $scopes
                : array_values(array_intersect($intersection, $scopes));
        }

        return $intersection;
    }

    #[Override]
    public function allowsEntry(
        Panel $panel,
        object $subject,
        ContextScopeInterface $tenant,
        string|UnitEnum $permission,
        ?string $scopeType = null,
        ?string $scopeId = null,
    ): bool {
        $gates = $this->gates();

        if ($gates === []) {
            return false;
        }

        return array_all($gates, fn ($gate) => $gate->allowsEntry($panel, $subject, $tenant, $permission, $scopeType, $scopeId));
    }
}
