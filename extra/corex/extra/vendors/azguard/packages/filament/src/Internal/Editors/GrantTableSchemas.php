<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Editors;

use AzGuard\Changes\GrantFilter;
use AzGuard\Filament\Contracts\FilamentFormExtension;
use AzGuard\Filament\Forms\SchemaFields;
use AzGuard\Filament\Internal\Support\RecordValue;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Packman\Attributes\Internal;

/**
 * Filter and create/edit form schemas for the Filament grant listing pages.
 *
 * @internal
 */
#[Internal]
final class GrantTableSchemas
{
    /**
     * @param  Closure(): ?GrantEditor  $editor
     * @return list<Component>
     */
    public static function filter(string $label, Closure $editor): array
    {
        $clearTarget = static function (Set $set): void {
            foreach (['tenant', 'key', 'subject', 'context_type', 'context', 'granted_by'] as $field) {
                $set($field, null);
            }
        };

        return [
            Select::make('panel')->label('Panel')
                ->options(static fn (): array => TargetSelector::current()->panels())
                ->default(static fn (): ?string => TargetSelector::current()->defaultPanel())
                ->selectablePlaceholder(false)
                ->live()
                ->afterStateUpdated($clearTarget),
            Select::make('tenant')->label('Tenant')
                ->searchable()
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => TargetSelector::current()->searchTenants($get->string('panel', isNullable: true), (string) $search))
                ->getOptionLabelUsing(static fn (Get $get, ?string $value): ?string => TargetSelector::current()->tenantLabel($get->string('panel', isNullable: true), $value))
                ->visible(static fn (Get $get): bool => TargetSelector::current()->choosesTenant($get->string('panel', isNullable: true)))
                ->live()
                ->afterStateUpdated(static function (Set $set): void {
                    foreach (['subject', 'context', 'granted_by'] as $field) {
                        $set($field, null);
                    }
                }),
            Select::make('key')->label($label)
                ->options(static fn (): array => $editor()?->grantable() ?? []),
            Select::make('subject')->label('Subject')
                ->searchable()
                ->getSearchResultsUsing(static fn (?string $search): array => $editor()?->searchSubjects((string) $search) ?? [])
                ->getOptionLabelUsing(static fn (?string $value): ?string => $editor()?->subjectLabel($value)),
            Select::make('context_type')->label('Context type')
                ->options(static function () use ($editor): array {
                    $resolved = $editor();

                    return $resolved === null ? [] : [GrantEditor::TENANT_WIDE => 'Whole tenant', ...$resolved->scopeTypes()];
                })
                ->live()
                ->afterStateUpdated(static fn (Set $set): mixed => $set('context', null)),
            Select::make('context')->label('Context')
                ->searchable()
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => $editor()?->inspectContexts($get->string('context_type', isNullable: true), (string) $search) ?? [])
                ->getOptionLabelUsing(static fn (Get $get, ?string $value): ?string => $editor()?->contextLabel($get->string('context_type', isNullable: true), $value))
                ->visible(static fn (Get $get): bool => filled($get('context_type')) && $get('context_type') !== GrantEditor::TENANT_WIDE),
            Select::make('state')->label('State')
                ->options([GrantFilter::ACTIVE => 'active', GrantFilter::EXPIRED => 'expired', GrantFilter::ORPHANED => 'orphaned', GrantFilter::ANY => 'any'])
                ->default(GrantFilter::ACTIVE)
                ->selectablePlaceholder(false),
            DateTimePicker::make('expires_before')->label('Expires before'),
            Select::make('granted_by')->label('Granted by')
                ->searchable()
                ->getSearchResultsUsing(static fn (?string $search): array => ['system' => 'system', ...($editor()?->searchSubjects((string) $search) ?? [])])
                ->getOptionLabelUsing(static fn (?string $value): ?string => $value === 'system' ? 'system' : $editor()?->subjectLabel($value)),
        ];
    }

    /**
     * The form of a new grant in the order of the editor: target panel and tenant, subject, role or permission, type of
     * context, context, expiry and the fields. A change of the panel or the tenant clears everything chosen after it.
     *
     * @param  Closure(Get): ?GrantEditor  $editor
     * @param  Closure(): list<FilamentFormExtension>  $extensions
     * @return list<mixed>
     */
    public static function create(string $label, Closure $editor, Closure $extensions): array
    {
        $after = (static fn (array $fields): Closure => static function (Set $set) use ($fields): void {
            foreach ($fields as $field) {
                $set(RecordValue::string($field, 'form field'), $field === 'fields' ? [] : null);
            }
        });

        return [
            Select::make('panel')->label('Panel')->required()
                ->options(static fn (): array => TargetSelector::current()->panels())
                ->live()
                ->afterStateUpdated($after(['tenant', 'subject', 'key', 'context_type', 'context', 'fields'])),
            Select::make('tenant')->label('Tenant')
                ->searchable()
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => TargetSelector::current()->searchTenants($get->string('panel', isNullable: true), (string) $search))
                ->getOptionLabelUsing(static fn (Get $get, ?string $value): ?string => TargetSelector::current()->tenantLabel($get->string('panel', isNullable: true), $value))
                ->visible(static fn (Get $get): bool => TargetSelector::current()->choosesTenant($get->string('panel', isNullable: true)))
                ->required(static fn (Get $get): bool => TargetSelector::current()->choosesTenant($get->string('panel', isNullable: true)))
                ->live()
                ->afterStateUpdated($after(['subject', 'key', 'context_type', 'context', 'fields'])),
            Select::make('subject')->label('Subject')->required()
                ->searchable()
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => $editor($get)?->searchSubjects((string) $search) ?? [])
                ->getOptionLabelUsing(static fn (Get $get, ?string $value): ?string => $editor($get)?->subjectLabel($value))
                ->live()
                ->afterStateUpdated($after(['context'])),
            Select::make('key')->label($label)->required()
                ->options(static fn (Get $get): array => $editor($get)?->grantable() ?? [])
                ->live()
                ->afterStateUpdated($after(['context_type', 'context'])),
            Select::make('context_type')->label('Context type')->required()
                ->options(static fn (Get $get): array => $editor($get)?->contextTypes($get->string('key', isNullable: true)) ?? [])
                ->live()
                ->afterStateUpdated($after(['context'])),
            Select::make('context')->label('Context')
                ->searchable()
                ->getSearchResultsUsing(static fn (Get $get, ?string $search): array => $editor($get)?->searchContexts(
                    $get->string('context_type', isNullable: true),
                    (string) $search,
                    $get->string('subject', isNullable: true),
                    $get->string('key', isNullable: true),
                    is_array($get('fields')) ? $get('fields') : [],
                ) ?? [])
                ->getOptionLabelUsing(static fn (Get $get, ?string $value): ?string => $editor($get)?->contextLabel(
                    $get->string('context_type', isNullable: true),
                    $value,
                    $get->string('subject', isNullable: true),
                    $get->string('key', isNullable: true),
                    is_array($get('fields')) ? $get('fields') : [],
                ))
                ->visible(static fn (Get $get): bool => filled($get('context_type')) && $get('context_type') !== GrantEditor::TENANT_WIDE)
                ->required(static fn (Get $get): bool => filled($get('context_type')) && $get('context_type') !== GrantEditor::TENANT_WIDE),
            DateTimePicker::make('until')->label('Until'),
            Group::make(static function (Get $get) use ($editor, $extensions): array {
                $target = $editor($get);

                return $target === null ? [] : SchemaFields::for($target->schema(), $target->fieldTarget(), $extensions());
            })->columns(2),
        ];
    }

    /**
     * @param  Closure(): list<mixed>  $fieldComponents
     * @return list<mixed>
     */
    public static function edit(Closure $fieldComponents): array
    {
        return [
            DateTimePicker::make('until')->label('Until'),
            Group::make($fieldComponents)->columns(2),
        ];
    }
}
