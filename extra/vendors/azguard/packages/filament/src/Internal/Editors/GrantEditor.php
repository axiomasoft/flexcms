<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Editors;

use AzGuard\Changes\ChangeResult;
use AzGuard\Changes\GrantDetails;
use AzGuard\Changes\GrantFilter;
use AzGuard\Changes\GrantPage;
use AzGuard\Changes\GrantRecord;
use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Directories\LookupContext;
use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Forms\SchemaFields;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Explanation;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Roles\BaseRole;
use AzGuard\Schema\FieldTarget;
use AzGuard\Schema\PanelSchema;
use AzGuard\Schema\PermissionSchema;
use AzGuard\Schema\RoleSchema;
use AzGuard\Support\ModelKey;
use Closure;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use UnexpectedValueException;

/**
 * The grants of one kind, role or permission, in the target panel and tenant of an editor, as the user who edits sees
 * and changes them.
 *
 * The editor is made from the panel and the tenant that `TargetSelector` checked; nothing else names the partition. Every
 * value of a form is a value of a Livewire payload, so each one is looked up again here before it is used: a subject
 * and a context must be described by the directory of the target panel, a role or a permission must be in its schema,
 * a type of context must be one the role or the permission is granted in, a grant id must be found by the grant manager
 * of the partition. What is not found is refused with a validation error and nothing is written. The writes run as the
 * user who edits, so the change pipes of the application see who delegates; the writer validates the values again.
 *
 * @internal
 */
#[Internal]
final readonly class GrantEditor
{
    /** How many subjects or contexts a search offers. */
    public const int LIMIT = 50;

    /** The value of the context type that grants in the whole tenant. */
    public const string TENANT_WIDE = '-';

    /**
     * @param  'role'|'permission'  $kind
     * @param  array<string, RoleSchema>  $rolesByKey
     * @param  array<string, PermissionSchema>  $permissionsByLocal
     * @param  array<string, class-string<Model>>  $subjectModelsByType
     */
    private function __construct(
        public PanelAccess $access,
        public string $kind,
        private PanelSchema $schema,
        private GrantRowPresenter $presenter,
        private array $rolesByKey,
        private array $permissionsByLocal,
        private array $subjectModelsByType,
    ) {}

    /**
     * @param  'role'|'permission'  $kind
     */
    public static function of(PanelAccess $access, string $kind): self
    {
        $schema = $access->schema();
        $roles = [];
        $permissions = [];
        $subjects = [];

        foreach ($schema->roles() as $role) {
            $roles[$role->key->key()] ??= $role;
        }

        foreach ($schema->permissions() as $permission) {
            $permissions[$permission->key->local()] ??= $permission;
        }

        foreach ($schema->subjects() as $type) {
            $subjects[$type->type] ??= $type->model;
        }

        return new self(
            $access,
            $kind,
            $schema,
            new GrantRowPresenter($access, $kind, $roles, $permissions),
            $roles,
            $permissions,
            $subjects,
        );
    }

    public function schema(): PanelSchema
    {
        return $this->schema;
    }

    public function fieldTarget(): FieldTarget
    {
        return $this->kind === 'role' ? FieldTarget::RoleGrant : FieldTarget::PermissionGrant;
    }

    /**
     * The roles or the permissions a grant can give, by key: the grantable roles, or the permissions decided by grants.
     *
     * @return array<string, string>
     */
    public function grantable(): array
    {
        $options = [];

        if ($this->kind === 'role') {
            foreach ($this->schema->roles() as $role) {
                if ($role->grantable) {
                    $options[$role->key->key()] = $role->label;
                }
            }

            return $options;
        }

        foreach ($this->schema->permissions() as $permission) {
            if ($permission->grantable()) {
                $options[$permission->key->local()] = $permission->label;
            }
        }

        return $options;
    }

    /**
     * Every permission of the target panel, by local name, also the ones a policy decides.
     *
     * @return array<string, string>
     */
    public function permissions(): array
    {
        $options = [];

        foreach ($this->schema->permissions() as $permission) {
            $options[$permission->key->local()] = $permission->label;
        }

        return $options;
    }

    /**
     * The types of context a role or a permission is granted in, by type; `TENANT_WIDE` stands for the whole tenant
     * where the definition allows it.
     *
     * @return array<string, string>
     */
    public function contextTypes(?string $key): array
    {
        $definition = $this->definition($key);

        if ($definition === null) {
            return [];
        }
        $labels = [];

        foreach ($this->schema->scopes() as $scope) {
            $labels[$scope->type] = $scope->label;
        }
        $types = $definition instanceof RoleSchema && $definition->scopeRequired ? [] : [self::TENANT_WIDE => 'Whole tenant'];

        foreach ($definition->contextTypes as $type) {
            $types[$type] = $labels[$type] ?? $type;
        }

        return $types;
    }

    /**
     * Every type of context of the target panel, by type.
     *
     * @return array<string, string>
     */
    public function scopeTypes(): array
    {
        $types = [];

        foreach ($this->schema->scopes() as $scope) {
            $types[$scope->type] = $scope->label;
        }

        return $types;
    }

    /**
     * The subjects of the target panel that match the term, by subject key; one search of the directory, at most
     * `LIMIT` of them.
     *
     * @return array<string, string>
     */
    public function searchSubjects(string $term): array
    {
        $options = [];

        foreach ($this->access->directories()->subjects()->search($term, $this->lookup(), self::LIMIT) as $option) {
            $options[$option->subject->key()] = $option->label;
        }

        return $options;
    }

    public function subjectLabel(?string $key): ?string
    {
        $subject = $this->subjectRef($key);

        return $subject === null ? null : $this->access->directories()->subjects()->describe($subject, $this->lookup())?->label;
    }

    /** The subject of a subject key when the directory of the target panel describes it. */
    public function subject(?string $key): ?SubjectRef
    {
        return $this->subjectLabel($key) === null ? null : $this->subjectRef($key);
    }

    /**
     * The contexts of a type that the directory offers for the grant of the role or the permission to the subject, with
     * the proposed values of the declared fields, by id; nothing until the subject is chosen and the type is one of the
     * definition.
     *
     * @param  array<mixed>  $proposed
     * @return array<string, string>
     */
    public function searchContexts(?string $type, string $term, ?string $subject, ?string $key, array $proposed = []): array
    {
        $target = $this->subject($subject);

        if ($target === null || $type === null || $type === self::TENANT_WIDE || ! array_key_exists($type, $this->contextTypes($key))) {
            return [];
        }
        $options = [];
        $lookup = $this->lookup($target, $this->definition($key), SchemaFields::declared($this->schema, $this->fieldTarget(), $proposed));

        foreach ($this->access->directories()->scopes($type)->search($type, $term, $lookup, self::LIMIT) as $option) {
            $options[(string) $option->scope->id()] = $option->label;
        }

        return $options;
    }

    /**
     * Every context of a type in the target tenant that matches the term, by id, without the eligibility of a grant:
     * for a filter or a question about access.
     *
     * @return array<string, string>
     */
    public function inspectContexts(?string $type, string $term): array
    {
        if ($type === null || ! array_key_exists($type, $this->scopeTypes())) {
            return [];
        }
        $options = [];
        $lookup = $this->lookup(phase: AssignmentScopePhase::Inspection);

        foreach ($this->access->directories()->scopes($type)->search($type, $term, $lookup, self::LIMIT) as $option) {
            $options[(string) $option->scope->id()] = $option->label;
        }

        return $options;
    }

    /** @param array<mixed> $proposed */
    public function contextLabel(?string $type, ?string $id, ?string $subject = null, ?string $key = null, array $proposed = []): ?string
    {
        $context = $this->contextRef($type, $id);
        $target = $subject === null ? null : $this->subject($subject);

        if ($subject !== null && $target === null) {
            return null;
        }
        $lookup = $target === null ? $this->lookup(phase: AssignmentScopePhase::Inspection)
            : $this->lookup($target, $this->definition($key), SchemaFields::declared($this->schema, $this->fieldTarget(), $proposed));

        return $context === null ? null : $this->access->directories()->scopes((string) $type)->describe($context, $lookup)?->label;
    }

    /** The context of a type and an id when the directory of the target panel describes it in the target tenant. */
    public function context(?string $type, ?string $id, ?LookupContext $lookup = null): ?AssignmentScopeRef
    {
        $context = $this->contextRef($type, $id);

        return $context === null || $this->access->directories()->scopes((string) $type)
            ->describe($context, $lookup ?? $this->lookup(phase: AssignmentScopePhase::Inspection)) === null ? null : $context;
    }

    /**
     * Grants the role or the permission of the form as the user who edits, after every value is checked again.
     *
     * @param  array<mixed>  $data  `subject`, `key`, `context_type`, `context`, `until`, `fields`
     *
     * @throws ValidationException when a value is not one the editor would offer
     */
    public function grant(array $data, Model $user): ChangeResult
    {
        $subject = $this->subject(EditorInput::text($data['subject'] ?? null)) ?? throw self::refused('subject', 'The subject is not known to the panel.');
        $key = EditorInput::text($data['key'] ?? null);
        $definition = $this->definition($key) ?? throw self::refused('key', 'The '.$this->kind.' is not defined in the panel.');
        $type = EditorInput::text($data['context_type'] ?? null) ?? self::TENANT_WIDE;

        if (! array_key_exists($type, $this->contextTypes($key))) {
            throw self::refused('context_type', 'The '.$this->kind.' is not granted in this type of context.');
        }
        $state = is_array($data['fields'] ?? null) ? $data['fields'] : null;
        $lookup = $this->lookup($subject, $definition, SchemaFields::declared($this->schema, $this->fieldTarget(), $state));
        $on = $type === self::TENANT_WIDE ? null
            : ($this->context($type, EditorInput::text($data['context'] ?? null), $lookup) ?? throw self::refused('context', 'The context is not known to the panel in this tenant.'));
        $until = EditorInput::momentForField($data['until'] ?? null, 'until', 'The expiry is not a date.');
        $fields = SchemaFields::values($this->schema, $this->fieldTarget(), $state);
        $access = $this->access->for($subject);

        return self::actingAs($user, fn (): ChangeResult => $this->kind === 'role'
            ? $access->grantRole((string) $key, on: $on, until: $until, fields: $fields)
            : $access->grantPermission((string) $key, on: $on, until: $until, fields: $fields));
    }

    /**
     * Replaces the expiry and the fields of a grant of the partition, while the grant still has the fingerprint the
     * form was filled from.
     *
     * @param  array<mixed>  $data  `until`, `fields`
     *
     * @throws ValidationException when the id is not a grant of this kind in the partition
     */
    public function update(string $id, ?string $fingerprint, array $data, Model $user): ChangeResult
    {
        $this->record($id) ?? throw self::refused('id', 'The grant is not in this panel and tenant.');
        $details = new GrantDetails(
            EditorInput::momentForField($data['until'] ?? null, 'until', 'The expiry is not a date.'),
            SchemaFields::values($this->schema, $this->fieldTarget(), is_array($data['fields'] ?? null) ? $data['fields'] : null),
        );

        return self::actingAs($user, fn (): ChangeResult => $this->access->grants()->update($id, $details, expectedFingerprint: $fingerprint));
    }

    /**
     * Revokes grants of the partition in one change; one id of another kind, panel, tenant or origin refuses all of them.
     *
     * @param  array<mixed>  $ids
     *
     * @throws ValidationException when an id is not a grant id of this kind
     */
    public function revoke(array $ids, Model $user): ChangeResult
    {
        foreach ($ids as $id) {
            if (! is_string($id) || ! str_starts_with($id, $this->kind.':')) {
                throw self::refused('ids', 'Only '.$this->kind.' grants are revoked here.');
            }
        }

        return self::actingAs($user, fn (): ChangeResult => $this->access->grants()->revokeMany(array_values($ids)));
    }

    /** A grant of this kind in the partition, found by the grant manager; null for any other id. */
    public function record(?string $id): ?GrantRecord
    {
        if ($id === null || ! str_starts_with($id, $this->kind.':')) {
            return null;
        }

        return $this->access->grants()->find($id);
    }

    public function page(GrantFilter $filter): GrantPage
    {
        // The labels of a page are read once for the lookup context of this editor: a new page reads them again.
        $this->presenter->resetPage();

        return $this->access->grants()->page($filter);
    }

    /**
     * A grant as a row of the table, with the labels of the directories and the schema.
     *
     * @return array{id: string, subject: string, subject_label: string, key: string, key_label: string, context_type: ?string, context: ?string, context_label: string, origin: string, until: ?string, granted_by: ?string, fields: array<string, mixed>, fingerprint: string}
     */
    public function row(GrantRecord $record): array
    {
        return $this->presenter->present($record, $this->lookup());
    }

    /**
     * Why the subject has the permission, or not, in the target tenant and the context.
     *
     * @throws ValidationException when the subject, the permission or the context is not one of the panel
     */
    public function explain(?string $subject, ?string $permission, ?string $type, ?string $context): Explanation
    {
        $target = $this->subject($subject) ?? throw self::refused('subject', 'The subject is not known to the panel.');
        $permission = EditorInput::text($permission);

        if ($permission === null || ! array_key_exists($permission, $this->permissions())) {
            throw self::refused('permission', 'The permission is not defined in the panel.');
        }
        $type = EditorInput::text($type);
        $on = $type === null || $type === self::TENANT_WIDE ? null
            : ($this->context($type, EditorInput::text($context)) ?? throw self::refused('context', 'The context is not known to the panel in this tenant.'));
        $request = AccessRequest::for($target, PermissionKey::of($this->access->definition()->id(), $permission))
            ->inTenant($this->access->scope()->tenant)->on($on)->traced();

        return $this->access->explain($request);
    }

    /**
     * What a directory search knows: the target panel and tenant, the user who edits and, once chosen, the target
     * subject, its model, the role and the proposed fields. An assignment lookup offers what a grant to that subject
     * would accept; an inspection lookup offers every context of the tenant.
     *
     * @param  array<string, mixed>  $proposed
     */
    public function lookup(
        ?SubjectRef $subject = null,
        RoleSchema|PermissionSchema|null $definition = null,
        array $proposed = [],
        AssignmentScopePhase $phase = AssignmentScopePhase::Assignment,
    ): LookupContext {
        $user = Filament::auth()->user();
        $actor = $user instanceof Model ? $user : null;
        $role = $definition instanceof RoleSchema ? app($definition->class) : null;

        return new LookupContext(
            panel: $this->access->definition(),
            scope: $this->access->scope(),
            actor: $actor === null ? null : FilamentContext::actor($this->access->definition(), $actor),
            actorModel: $actor,
            subject: $subject,
            user: $subject === null ? null : $this->subjectModel($subject),
            role: $role instanceof BaseRole ? $role : null,
            proposed: $proposed,
            phase: $phase,
            now: new DateTimeImmutable,
        );
    }

    private function definition(?string $key): RoleSchema|PermissionSchema|null
    {
        return $key === null ? null : ($this->kind === 'role' ? ($this->rolesByKey[$key] ?? null) : ($this->permissionsByLocal[$key] ?? null));
    }

    /** The model of a subject, by the subject model the schema names for its type. */
    private function subjectModel(SubjectRef $subject): ?Model
    {
        $model = $this->subjectModelsByType[$subject->type()] ?? null;

        return $model === null ? null : ModelKey::find($model::query(), $subject->id());
    }

    private function subjectRef(?string $key): ?SubjectRef
    {
        $parts = $key === null ? [] : explode(':', $key, 2);

        if (count($parts) !== 2) {
            return null;
        }

        try {
            return SubjectRef::of($parts[0], $parts[1]);
        } catch (InvalidIdentityException) {
            return null;
        }
    }

    private function contextRef(?string $type, ?string $id): ?AssignmentScopeRef
    {
        if ($type === null || $id === null || $type === self::TENANT_WIDE || ! array_key_exists($type, $this->scopeTypes())) {
            return null;
        }

        try {
            return AssignmentScopeRef::of($type, $id);
        } catch (InvalidIdentityException) {
            return null;
        }
    }

    private static function refused(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }

    /**
     * The change written in the name of the user; the facade returns what the callback returns, typed here.
     *
     * @param  Closure(): ChangeResult  $change
     */
    private static function actingAs(Model $user, Closure $change): ChangeResult
    {
        $result = AzGuard::actingAs($user, $change);

        return $result instanceof ChangeResult ? $result : throw new UnexpectedValueException('A grant change returned no change result.');
    }
}
