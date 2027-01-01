<?php

declare(strict_types=1);

namespace Flex\Access\Access\Internal;

use AzGuard\AzGuard;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Data\AccessDecision;
use Flex\Access\Data\RecordContext;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Exceptions\ExactVisibilityUnavailable;
use Flex\Access\GuestPrincipal;
use Flex\Access\Laravel\AuthOptions;
use Flex\Access\Laravel\ScopeResolver;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\RevocablePrincipal;
use Illuminate\Database\Eloquent\Builder;
use NoDiscard;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Data\Entities\EntityDefinition;

/**
 * Direct AzGuard-backed AccessChecker and ScopeResolver (zero legacy matrix engine).
 */
#[Internal]
final readonly class PanelAccessChecker implements AccessChecker, AccessDecider, ScopeResolver
{
    public function __construct(
        private AzGuard $authorization,
        private CoreXAccessContextMapper $contexts,
        private AuthOptions $options,
        private ?EntityRegistry $entities = null,
    ) {}

    public function allowed(Principal $p, string $entityKey, string $action): bool
    {
        return $this->decide($p, $entityKey, $action)->isAllowed();
    }

    public function canOnRecord(Principal $p, string $action, object $record): bool
    {
        $entity = $this->entities?->forModel($record::class);
        if (! $entity instanceof EntityDefinition) {
            return false;
        }

        return $this->decide($p, $entity->handle, $action, $record)->isAllowed();
    }

    #[NoDiscard]
    public function decide(Principal $p, string $entityKey, string $action, ?object $record = null): AccessDecision
    {
        if ($p instanceof GuestPrincipal || ($p instanceof AccessPrincipal && $p->kind === PrincipalKind::Guest)) {
            return AccessDecision::Deny;
        }

        if ($p instanceof RevocablePrincipal && ! $p->mayAct()) {
            return AccessDecision::Deny;
        }

        $key = $this->permission($entityKey, $action);
        if (! $key instanceof PermissionKey) {
            return AccessDecision::NotFound;
        }

        $scope = $this->contexts->scope();
        if (! $scope instanceof AccessScope) {
            return AccessDecision::Deny;
        }

        if ($record instanceof ProvidesAccessScope && ! $scope->equals($record->azguardScope())) {
            return AccessDecision::NotFound;
        }

        if ($p instanceof AccessPrincipal && ! $p->hasAbility($key->local())) {
            return AccessDecision::Deny;
        }

        $request = AccessRequest::for($this->contexts->subject($p), $key)->inScope($scope, $record);

        try {
            return $this->authorization->panel($key->panel())->decide($request)->allowed() ? AccessDecision::Allow : AccessDecision::Deny;
        } catch (SubjectNotAcceptedException) {
            return AccessDecision::Deny;
        }
    }

    public function apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder
    {
        $entity = $this->entities?->forModel($q->getModel()::class);
        $scope = (! $this->entities instanceof EntityRegistry || $entity?->handle === $entityKey) ? $this->contexts->scope($ctx) : null;

        $key = $this->permission($entityKey, $action);
        if (! $scope instanceof AccessScope || ! $key instanceof PermissionKey) {
            $q->getQuery()->whereRaw('1 = 0');

            return $q;
        }

        $panel = $this->authorization->panel($key->panel());

        try {
            return $panel->visibility()->visibleTo(
                $panel->definition(),
                $q,
                $this->contexts->subject($p),
                $key->full(),
                $scope,
            );
        } catch (VisibilityNotSupportedException $exception) {
            throw new ExactVisibilityUnavailable(reason: $exception->reason, component: $exception->component, previous: $exception);
        }
    }

    /**
     * Finds the declared permission: modules publish `{entity}.{action}`, or an area
     * permission such as `forms.read` that callers pass as the action.
     */
    private function permission(string $entityKey, string $action): ?PermissionKey
    {
        foreach (str_contains($action, '.') ? [$entityKey.'.'.$action, $action] : [$entityKey.'.'.$action] as $local) {
            $panelId = $this->options->policyPanels[$local] ?? $this->options->panel;
            $key = PermissionKey::of($panelId, $local);
            if ($this->authorization->panel($panelId)->catalog()->has($key)) {
                return $key;
            }
        }

        return null;
    }
}
