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
use Flex\Access\Data\AccessOptions;
use Flex\Access\Data\AccessSubject;
use Flex\Access\Data\RecordContext;
use Flex\Access\Exceptions\ExactVisibilityUnavailable;
use Flex\Access\Laravel\ScopeResolver;
use Flex\Foundation\Context\Contracts\Principal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use NoDiscard;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Data\Entities\EntityDefinition;

/**
 * Resolve permissions once for both individual decisions and SQL visibility.
 */
#[Internal]
final readonly class PanelAccessChecker implements AccessChecker, AccessDecider, ScopeResolver
{
    public function __construct(
        private AzGuard $authorization,
        private FlexAccessContextMapper $contexts,
        private AccessOptions $options,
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
        $subject = $this->contexts->subject($p);
        if (! $subject instanceof AccessSubject) {
            return AccessDecision::Deny;
        }

        $key = $this->permission($entityKey, $action);
        if (! $key instanceof PermissionKey) {
            return AccessDecision::NotFound;
        }

        $scope = $this->contexts->scope();
        if (! $scope instanceof AccessScope || ! $subject->allows($key)) {
            return AccessDecision::Deny;
        }

        if ($record instanceof ProvidesAccessScope && ! $scope->equals($record->azguardScope())) {
            return AccessDecision::NotFound;
        }

        $request = AccessRequest::for($subject->owner, $key)->inScope($scope, $record);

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
        $subject = $this->contexts->subject($p);
        if (! $scope instanceof AccessScope || ! $key instanceof PermissionKey || ! $subject instanceof AccessSubject || ! $subject->allows($key)) {
            return $this->denyQuery($q);
        }

        $panel = $this->authorization->panel($key->panel());

        try {
            return $panel->visibility()->visibleTo(
                $panel->definition(),
                $q,
                $subject->owner,
                $key->full(),
                $scope,
            );
        } catch (SubjectNotAcceptedException) {
            return $this->denyQuery($q);
        } catch (VisibilityNotSupportedException $exception) {
            throw new ExactVisibilityUnavailable(reason: $exception->reason, component: $exception->component, previous: $exception);
        }
    }

    /**
     * Replace the query on denial. Appending a false predicate to an existing disjunction
     * only suppresses its last branch, and a later first() would override a zero limit.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function denyQuery(Builder $query): Builder
    {
        $empty = $query->getModel()->newModelQuery()->getQuery()->whereRaw('1 = 0');

        return $query->setQuery($empty);
    }

    /**
     * Finds the declared permission: modules publish `{entity}.{action}`, or an area
     * permission such as `forms.read` that callers pass as the action.
     */
    private function permission(string $entityKey, string $action): ?PermissionKey
    {
        foreach (str_contains($action, '.') ? [$entityKey.'.'.$action, $action] : [$entityKey.'.'.$action] as $local) {
            $key = $this->options->permission($local);
            if ($this->authorization->panel($key->panel())->catalog()->has($key)) {
                return $key;
            }
        }

        return null;
    }
}
