<?php

declare(strict_types=1);

namespace FlexCMS\Access\Access\Internal;

use AzGuard\AzGuard;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Access\Data\AccessDecision;
use FlexCMS\Access\Data\RecordContext;
use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\Exceptions\ExactVisibilityUnavailable;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Access\Laravel\AuthOptions;
use FlexCMS\Access\Laravel\ScopeResolver;
use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use Illuminate\Database\Eloquent\Builder;
use NoDiscard;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Data\Entities\EntityDefinition;

/**
 * Direct AzGuard-backed AccessChecker and ScopeResolver (zero legacy matrix engine).
 */
#[Internal]
final readonly class PanelAccessChecker implements AccessChecker, ScopeResolver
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

        if ($this->entities instanceof EntityRegistry && ! $this->entities->has($entityKey)) {
            return AccessDecision::NotFound;
        }

        $scope = $this->contexts->scope();
        if (! $scope instanceof AccessScope) {
            return AccessDecision::Deny;
        }

        if ($record instanceof ProvidesAccessScope && ! $scope->equals($record->azguardScope())) {
            return AccessDecision::NotFound;
        }

        $permission = $entityKey.'.'.$action;
        if ($p instanceof AccessPrincipal && ! $p->hasAbility($permission)) {
            return AccessDecision::Deny;
        }

        $panelId = $this->options->policyPanels[$permission] ?? $this->options->panel;
        $subject = $this->contexts->subject($p);
        $request = AccessRequest::for($subject, PermissionKey::of($panelId, $permission))->inScope($scope, $record);

        $panel = $this->authorization->panel($panelId);

        return $panel->decide($request)->allowed() ? AccessDecision::Allow : AccessDecision::Deny;
    }

    public function apply(Builder $q, Principal $p, string $entityKey, string $action, ?RecordContext $ctx = null): Builder
    {
        $entity = $this->entities?->forModel($q->getModel()::class);
        $scope = (! $this->entities instanceof EntityRegistry || $entity?->handle === $entityKey) ? $this->contexts->scope($ctx) : null;

        if (! $scope instanceof AccessScope) {
            $q->getQuery()->whereRaw('1 = 0');

            return $q;
        }

        $permission = $entityKey.'.'.$action;
        $panelId = $this->options->policyPanels[$permission] ?? $this->options->panel;
        $panel = $this->authorization->panel($panelId);

        try {
            return $panel->visibility()->visibleTo(
                $panel->definition(),
                $q,
                $this->contexts->subject($p),
                PermissionKey::of($panelId, $permission)->full(),
                $scope,
            );
        } catch (VisibilityNotSupportedException $exception) {
            throw new ExactVisibilityUnavailable(reason: $exception->reason, component: $exception->component, previous: $exception);
        }
    }
}
