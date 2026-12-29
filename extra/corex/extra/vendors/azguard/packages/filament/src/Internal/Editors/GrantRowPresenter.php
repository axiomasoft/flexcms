<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Editors;

use AzGuard\Changes\GrantRecord;
use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Contracts\Scopes\AssignmentScopeDirectory;
use AzGuard\Contracts\Subjects\SubjectDirectory;
use AzGuard\Directories\LookupContext;
use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Schema\PermissionSchema;
use AzGuard\Schema\RoleSchema;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Formats stored grant records into Filament table rows with a per-page label cache.
 *
 * @internal
 */
#[Internal]
final class GrantRowPresenter
{
    /** @var array<string, string> */
    private array $labels = [];

    /** @var array<string, AssignmentScopeDirectory> */
    private array $scopeDirectories = [];

    private ?SubjectDirectory $subjectDirectory = null;

    /**
     * @param  'role'|'permission'  $kind
     * @param  array<string, RoleSchema>  $rolesByKey
     * @param  array<string, PermissionSchema>  $permissionsByLocal
     */
    public function __construct(
        private readonly PanelAccess $access,
        private readonly string $kind,
        private readonly array $rolesByKey,
        private readonly array $permissionsByLocal,
    ) {}

    public function resetPage(): void
    {
        $this->labels = [];
    }

    /**
     * A grant as a row of the table, with the labels of the directories and the schema.
     *
     * @return array{id: string, subject: string, subject_label: string, key: string, key_label: string, context_type: ?string, context: ?string, context_label: string, origin: string, until: ?string, granted_by: ?string, fields: array<string, mixed>, fingerprint: string}
     */
    public function present(GrantRecord $record, LookupContext $lookup): array
    {
        $key = $record->role?->key() ?? $record->permission?->local() ?? '';
        $context = $record->scope->context;

        return [
            'id' => $record->id,
            'subject' => $record->subject->key(),
            'subject_label' => $this->subjectLabelOf($record->subject, $lookup),
            'key' => $key,
            'key_label' => ($this->kind === 'role' ? ($this->rolesByKey[$key] ?? null)?->label : ($this->permissionsByLocal[$key] ?? null)?->label) ?? $key,
            'context_type' => $context->type(),
            'context' => $context->id(),
            'context_label' => $context->isGlobal() ? 'Whole tenant' : $this->describeContext($context, $lookup),
            'origin' => $record->origin,
            'until' => $record->until?->format(DATE_ATOM),
            'granted_by' => $this->actorLabel($record->actor, $lookup),
            'fields' => $record->fields,
            'fingerprint' => $record->fingerprint,
        ];
    }

    private function describeContext(AssignmentScopeRef $context, LookupContext $lookup): string
    {
        try {
            $type = (string) $context->type();

            return ($this->scopeDirectories[$type] ??= $this->access->directories()->scopes($type))->describe($context, $lookup)->label ?? $context->key();
        } catch (Throwable) {
            // The type of an orphaned grant may be gone from the panel; the row is still shown for cleanup.
            return $context->key();
        }
    }

    /** The label of a subject, described once per page: the editor has one panel, tenant and acting user. */
    private function subjectLabelOf(SubjectRef $subject, LookupContext $lookup): string
    {
        $key = $subject->key();

        return $this->labels[$key] ??= ($this->subjectDirectory ??= $this->access->directories()->subjects())->describe($subject, $lookup)->label ?? $key;
    }

    private function actorLabel(?ActorRef $actor, LookupContext $lookup): ?string
    {
        if ($actor === null) {
            return null;
        }

        if ($actor->id === null) {
            return 'system'.($actor->reason === null ? '' : ' ('.$actor->reason.')');
        }

        try {
            $subject = SubjectRef::of($actor->type, $actor->id);
        } catch (InvalidIdentityException) {
            return $actor->type.':'.$actor->id;
        }

        return $this->subjectLabelOf($subject, $lookup);
    }
}
