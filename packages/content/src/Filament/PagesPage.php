<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use FlexCMS\Content\CreatePage;
use FlexCMS\Content\PageWorkspace;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Registries\NavigationRegistry;
use Illuminate\Support\Str;

final class PagesPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'pages-list';

    protected static ?string $azguardKey = 'pages-list';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 10;

    protected string $view = 'content::filament.pages-page';

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return self::t('admin.pages.navigation');
    }

    public function getTitle(): string
    {
        return self::t('admin.pages.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(self::t('admin.pages.actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(self::t('admin.pages.actions.create'))
                ->schema([
                    TextInput::make('title')
                        ->label(self::t('admin.pages.editor.title'))
                        ->required()
                        ->maxLength(200),
                    TextInput::make('slug')
                        ->label(self::t('admin.pages.editor.slug'))
                        ->required()
                        ->maxLength(120),
                    TextInput::make('description')
                        ->label(self::t('admin.pages.editor.seo_description'))
                        ->maxLength(320),
                ])
                ->action(function (array $data): void {
                    $scope = app(ExecutionContext::class);
                    $viewer = app(Principal::class);

                    $nodeId = app(CreatePage::class)->handle($scope, $viewer, static fn (): array => [
                        'operationKey' => (string) Str::uuid(),
                        'locale' => $scope->locale,
                        'title' => is_string($data['title'] ?? null) ? $data['title'] : '',
                        'slug' => is_string($data['slug'] ?? null) ? $data['slug'] : '',
                        'description' => is_string($data['description'] ?? null) ? $data['description'] : '',
                        'index' => true,
                    ]);

                    Notification::make()
                        ->success()
                        ->title(self::t('admin.pages.messages.saved'))
                        ->send();

                    $this->redirect(PageEditorPage::getUrl(['nodeId' => $nodeId, 'locale' => $scope->locale]));
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('title')
                    ->label(self::t('admin.pages.columns.title'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('path')
                    ->label(self::t('admin.pages.columns.path'))
                    ->searchable(),
                TextColumn::make('locale')
                    ->label(self::t('admin.pages.columns.locale'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(self::t('admin.pages.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'draft' ? 'warning' : 'success')
                    ->formatStateUsing(static fn (string $state): string => $state === 'draft'
                        ? self::t('admin.pages.statuses.draft')
                        : self::t('admin.pages.statuses.published')),
                TextColumn::make('revision')
                    ->label(self::t('admin.pages.columns.version')),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(self::t('admin.pages.filters.status'))
                    ->options([
                        'draft' => self::t('admin.pages.statuses.draft'),
                        'revision' => self::t('admin.pages.statuses.published'),
                    ]),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(self::t('admin.pages.actions.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->url(static fn (array $record): string => PageEditorPage::getUrl([
                        'nodeId' => is_string($record['nodeId'] ?? null) ? $record['nodeId'] : '',
                        'locale' => is_string($record['locale'] ?? null) ? $record['locale'] : '',
                    ])),
            ])
            ->emptyStateHeading(self::t('admin.pages.plural_label'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $scope = app(ExecutionContext::class);
        $viewer = app(Principal::class);
        $rows = [];

        foreach (app(PageWorkspace::class)->index($scope, $viewer) as $page) {
            $nodeId = is_string($page['nodeId'] ?? null) ? $page['nodeId'] : '';
            $locale = is_string($page['locale'] ?? null) ? $page['locale'] : '';
            $revision = is_int($page['revision'] ?? null) ? $page['revision'] : null;
            $draftVersion = is_int($page['draftVersion'] ?? null) ? $page['draftVersion'] : null;
            $key = $nodeId.':'.$locale;
            $rows[$key] = [
                'nodeId' => $nodeId,
                'title' => is_string($page['title'] ?? null) ? $page['title'] : '',
                'path' => is_string($page['path'] ?? null) ? $page['path'] : '—',
                'locale' => $locale,
                'status' => is_string($page['status'] ?? null) ? $page['status'] : '',
                'revision' => $revision !== null ? 'r'.$revision : ($draftVersion !== null ? 'd'.$draftVersion : '—'),
            ];
        }

        return $rows;
    }

    private static function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
