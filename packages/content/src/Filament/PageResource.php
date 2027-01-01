<?php

declare(strict_types=1);

namespace Flex\Content\Filament;

use AzGuard\AzGuard;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Panels\Reads;
use BackedEnum;
use Filament\FilamentManager;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Content\Filament\Resources\Pages\EditPageRecord;
use Flex\Content\Filament\Resources\Pages\ListPages;
use Flex\Content\Models\Document;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Packman\Filament\PackmanFilamentPlugin;

final class PageResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = Document::class;

    #[\Override]
    protected static ?string $slug = 'pages';

    protected static ?string $azguardKey = 'pages';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    #[\Override]
    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.pages.navigation', 'Pages');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('handle')
                ->label('Handle')
                ->required()
                ->maxLength(96),
            Select::make('kind')
                ->label('Kind')
                ->options([
                    'page' => 'Page',
                    'section' => 'Section',
                    'menu' => 'Menu',
                    'global' => 'Global',
                ])
                ->required(),
            TextInput::make('blueprint_key')
                ->label('Blueprint')
                ->maxLength(64),
            Hidden::make('lock_version')
                ->default(1),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(self::includeEditableDocumentId(...))
            ->recordUrl(static fn (Document $record): ?string => $record->getAttribute('editable_document_id') === $record->document_id
                ? self::getUrl('edit', ['record' => $record])
                : null)
            ->columns([
                TextColumn::make('handle')->searchable()->weight('medium'),
                TextColumn::make('kind')->badge(),
                TextColumn::make('blueprint_key')->default('—'),
                TextColumn::make('lock_version')->label('Lock Version')->numeric(),
                TextColumn::make('editable_document_id')
                    ->label('')
                    ->formatStateUsing(static fn (): string => self::trans('filament-actions::edit.single.label', 'Edit'))
                    ->icon(Heroicon::PencilSquare)
                    ->color('primary'),
            ]);
    }

    /**
     * Project update visibility for navigation only. The edit route reauthorizes the record.
     *
     * @param  Builder<Document>  $query
     */
    private static function includeEditableDocumentId(Builder $query, FilamentManager $filament, AzGuard $authorization): void
    {
        $panel = $filament->getCurrentPanel();
        $plugins = $panel?->getPlugins() ?? [];
        $azguard = $plugins[AzGuardPlugin::ID] ?? null;
        $packman = $plugins[PackmanFilamentPlugin::ID] ?? null;
        $user = $panel?->auth()->user();
        if (! $azguard instanceof AzGuardPlugin || ! $azguard->isEnforced()
            || ! $packman instanceof PackmanFilamentPlugin || ! $packman->isEnforced()
            || $packman->getGuardPanel() !== $azguard->getGuardPanel()
            || ($packman->getAbilityAliases()['edit'] ?? null) !== 'update'
            || ! $user instanceof Model || ! $user instanceof AzGuardSubject) {
            return;
        }

        $access = $authorization->panel($azguard->getGuardPanel());
        $permission = self::$azguardKey.'.update';
        if ($access->definition()->settings()->reads() !== Reads::Primary || ! $access->catalog()->has($permission)) {
            return;
        }

        $documents = $query->getQuery()->useWritePdo();
        try {
            $editable = $access->visibility()->visibleTo($access->definition(), Document::query(), $user, $permission);
        } catch (VisibilityNotSupportedException $failure) {
            if (! in_array($failure->reason, ['missing_exact_adapter', 'unsupported_predicate'], true)) {
                throw $failure;
            }

            // Only check rows returned by the scoped, paginated view query.
            $query->afterQuery(static function (Collection $rows): void {
                foreach ($rows as $record) {
                    if ($record instanceof Document) {
                        $record->setAttribute('editable_document_id', self::canEdit($record) ? $record->document_id : null);
                        $record->syncOriginalAttribute('editable_document_id');
                    }
                }
            });

            return;
        }

        // A document ID is unique only within its installation and site.
        $documents->addSelect([
            'editable_document_id' => $documents->newQuery()
                ->fromSub($editable, 'editable')
                ->select('editable.document_id')
                ->whereColumn('editable.installation_id', 'cms_documents.installation_id')
                ->whereColumn('editable.site_id', 'cms_documents.site_id')
                ->whereColumn('editable.document_id', 'cms_documents.document_id'),
        ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListPages::route('/'),
            'edit' => EditPageRecord::route('/{record}/edit'),
        ];
    }

    private static function trans(string $key, string $fallback): string
    {
        if (! function_exists('app') || ! app()->bound('translator')) {
            return $fallback;
        }
        $value = __($key);

        return is_string($value) && $value !== $key ? $value : $fallback;
    }
}
