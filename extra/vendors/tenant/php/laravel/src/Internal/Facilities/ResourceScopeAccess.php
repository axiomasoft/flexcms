<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Closure;
use OutOfBoundsException;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Enums\RuntimeProfile;

/** Selects the facet advertised by the active Laravel profile or a custom profile's resource capability. */
#[Internal]
final class ResourceScopeAccess
{
    public static function fromPhase(PhaseContext $context): ResourceScope
    {
        return self::resolve($context->candidate(), $context->require(...));
    }

    public static function tryFromPhase(PhaseContext $context): ?ResourceScope
    {
        try {
            return self::resolve($context->candidate(), $context->require(...));
        } catch (OutOfBoundsException|ScopeRequired|UnsupportedProfile|TenantFailure) {
            return null;
        }
    }

    public static function tryFromRestore(RestoreContext $context): ?ResourceScope
    {
        try {
            return self::resolve($context->previous(), $context->require(...));
        } catch (ContextUnavailable|OutOfBoundsException|ScopeRequired|UnsupportedProfile|TenantFailure) {
            return null;
        }
    }

    public static function fromResolved(ResolvedIsolation $resolved): ResourceScope
    {
        return self::resolve($resolved->context, $resolved->facets->require(...));
    }

    /** @param Closure(CapabilityId): FacetAccess $require */
    private static function resolve(ContextState $state, Closure $require): ResourceScope
    {
        $profile = $state->context?->profile->id ?? throw new ScopeRequired;
        $known = match ($profile) {
            RuntimeProfile::PgDatabase->value => 'tenant:database',
            RuntimeProfile::Scoped->value, ProfileRef::single()->id => 'tenant:resource',
            default => null,
        };

        if ($known === null) {
            try {
                $scope = $require(self::capabilityId('tenant:resource'));
            } catch (OutOfBoundsException $failure) {
                throw new UnsupportedProfile([$failure]);
            }
            if (! $scope instanceof ResourceScope) {
                throw new UnsupportedProfile;
            }
            ResourceScopeValidation::assertValid($scope->prefix, $scope->durableRoot, $scope->ephemeralRoot, $scope->sessionRoot);

            return $scope;
        }

        $scope = $require(self::capabilityId($known));
        if (! $scope instanceof ResourceScope || ($profile === RuntimeProfile::PgDatabase->value && ! $scope instanceof ResourceDescriptor)) {
            throw new TenantFailure('unsupported_capability');
        }
        ResourceScopeValidation::assertValid($scope->prefix, $scope->durableRoot, $scope->ephemeralRoot, $scope->sessionRoot);

        return $scope;
    }

    private static function capabilityId(string $id): CapabilityId
    {
        /** @var array<string, CapabilityId> $cache */
        static $cache = [];

        return $cache[$id] ??= new CapabilityId($id);
    }
}
