<?php

declare(strict_types=1);

namespace FlexCMS\Access\Access\Internal;

use Closure;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Access\Exceptions\ExactVisibilityUnavailable;
use FlexCMS\Access\Laravel\ScopeResolver;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Contracts\FieldUseSnapshot;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\DataScopeAccessDecision;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Data\Data\FieldSelection;
use FlexCMS\Foundation\Data\Data\FieldUsePlan;
use FlexCMS\Foundation\Data\Data\FieldUseRequest;
use FlexCMS\Foundation\Data\Data\RecordRef;
use FlexCMS\Foundation\Data\Enums\FieldUse;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Packman\Modules\Contracts\Entities\EntityRegistry;

/**
 * Field-level access policy backed directly by AccessChecker + AzGuard ScopeResolver.
 */
#[Internal]
final readonly class ScopedFieldPolicy implements DataScopeAuthorizer, FieldUseSnapshot
{
    public function __construct(
        private CurrentWorkScope $work,
        private Factory $auth,
        private EntityRegistry $entities,
        private AccessChecker $checker,
        private ScopeResolver $visibility,
    ) {}

    public function authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision
    {
        $principal = $this->principal($scope);
        if (! $principal instanceof Principal) {
            return new DataScopeAccessDecision(allowed: false, reasonCode: 'policy.denied');
        }

        $model = $this->model($record->entity);
        if (! $model instanceof Model) {
            return new DataScopeAccessDecision(allowed: false, reasonCode: 'policy.denied');
        }

        $this->work->assert(scope: $scope, connection: $model->getConnection());
        $row = $model->newQuery()->find($record->id);

        if ($row instanceof Model) {
            foreach ($this->actions(fields: $fields, use: $use) as $action) {
                $allowed = $this->checker instanceof PanelAccessChecker
                    ? $this->checker->decide(p: $principal, entityKey: $record->entity, action: $action, record: $row)->isAllowed()
                    : $this->checker->canOnRecord(p: $principal, action: $action, record: $row);
                if (! $allowed) {
                    return new DataScopeAccessDecision(allowed: false, reasonCode: 'policy.denied');
                }
            }

            return new DataScopeAccessDecision(allowed: true, reasonCode: 'policy.allowed');
        }

        return new DataScopeAccessDecision(allowed: false, reasonCode: 'policy.denied');
    }

    public function plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan
    {
        $principal = $this->principal($scope);
        $model = $this->model($entity->value);

        if (! $principal instanceof Principal || ! $model instanceof Model) {
            return FieldUsePlan::denied();
        }

        $this->work->assert(scope: $scope, connection: $model->getConnection());
        $actions = $this->actions(fields: $request->fields, use: $request->use);
        $corpus = $model->newQuery()->toBase();

        foreach ($actions as $action) {
            $allowed = $this->checker instanceof PanelAccessChecker
                ? $this->checker->decide(p: $principal, entityKey: $entity->value, action: $action)->isAllowed()
                : $this->checker->allowed(p: $principal, entityKey: $entity->value, action: $action);
            if (! $allowed) {
                return FieldUsePlan::denied();
            }

            try {
                $visible = $this->visibility->apply(q: $model->newQuery(), p: $principal, entityKey: $entity->value, action: $action);
            } catch (ExactVisibilityUnavailable) {
                return FieldUsePlan::denied();
            }
            $corpus->whereIn($model->getQualifiedKeyName(), $visible->toBase()->select($model->getQualifiedKeyName()));
        }

        $context = [$scope, $entity->value, $actions];
        $ids = [];
        foreach ($corpus->orderBy($model->getQualifiedKeyName())->limit(1001)->pluck($model->getQualifiedKeyName()) as $key) {
            if (! is_string($key) && ! is_int($key)) {
                return FieldUsePlan::denied();
            }
            $ids[] = (string) $key;
        }

        if (count($ids) > 1000) {
            return FieldUsePlan::denied();
        }

        return FieldUsePlan::scoped(witness: hash('sha256', json_encode([$context, $ids], JSON_THROW_ON_ERROR)), recordIds: $ids);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    public function inSnapshot(DataScope $scope, EntityHandle $entity, Closure $read): mixed
    {
        $this->work->assert(scope: $scope);

        return $read();
    }

    private function principal(DataScope $scope): ?Principal
    {
        $this->work->assert($scope);
        $principal = $this->auth->guard()->user();

        return $principal instanceof Principal
            && $principal->principalId() === $scope->principalId
            && $principal->principalType()->value === $scope->principalKind
            ? $principal
            : null;
    }

    private function model(string $handle): ?Model
    {
        $type = $this->entities->has($handle) ? $this->entities->get($handle)->model : null;

        return $type !== null && is_subclass_of($type, Model::class) ? new $type : null;
    }

    /** @return list<string> */
    private function actions(FieldSelection $fields, FieldUse $use): array
    {
        $actions = [$use->value];
        foreach ($fields->fields as $id) {
            $actions[] = 'field.'.$id.'.'.$use->value;
        }

        return $actions;
    }
}
