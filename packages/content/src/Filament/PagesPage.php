<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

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
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class PagesPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'pages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 10;

    protected string $view = 'content::filament.pages-page';

    public static function siteRight(): string
    {
        return 'read';
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.content');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.pages.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.pages.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('admin.pages.actions.create'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(__('admin.pages.actions.create'))
                ->schema([
                    TextInput::make('title')
                        ->label(__('admin.pages.editor.title'))
                        ->required()
                        ->maxLength(200),
                    TextInput::make('slug')
                        ->label(__('admin.pages.editor.slug'))
                        ->required()
                        ->maxLength(120),
                    TextInput::make('description')
                        ->label(__('admin.pages.editor.seo_description'))
                        ->maxLength(320),
                ])
                ->action(function (array $data): void {
                    $scope = app(SiteScope::class);
                    $viewer = app(Viewer::class);

                    $nodeId = app(CreatePage::class)->handle($scope, $viewer, static fn (): array => [
                        'operationKey' => (string) Str::uuid(),
                        'locale' => $scope->locale,
                        'title' => (string) ($data['title'] ?? ''),
                        'slug' => (string) ($data['slug'] ?? ''),
                        'description' => (string) ($data['description'] ?? ''),
                        'index' => true,
                    ]);

                    Notification::make()
                        ->success()
                        ->title(__('admin.pages.messages.saved'))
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
                    ->label(__('admin.pages.columns.title'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('path')
                    ->label(__('admin.pages.columns.path'))
                    ->searchable(),
                TextColumn::make('locale')
                    ->label(__('admin.pages.columns.locale'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(__('admin.pages.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'draft' ? 'warning' : 'success')
                    ->formatStateUsing(static fn (string $state): string => $state === 'draft'
                        ? __('admin.pages.statuses.draft')
                        : __('admin.pages.statuses.published')),
                TextColumn::make('revision')
                    ->label(__('admin.pages.columns.version')),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.pages.filters.status'))
                    ->options([
                        'draft' => __('admin.pages.statuses.draft'),
                        'revision' => __('admin.pages.statuses.published'),
                    ]),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('admin.pages.actions.edit'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->url(static fn (array $record): string => PageEditorPage::getUrl([
                        'nodeId' => (string) ($record['nodeId'] ?? ''),
                        'locale' => (string) ($record['locale'] ?? ''),
                    ])),
            ])
            ->emptyStateHeading(__('admin.pages.plural_label'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $scope = app(SiteScope::class);
        $viewer = app(Viewer::class);
        $rows = [];

        foreach (app(PageWorkspace::class)->index($scope, $viewer) as $page) {
            $key = $page['nodeId'].':'.$page['locale'];
            $rows[$key] = [
                'nodeId' => (string) $page['nodeId'],
                'title' => (string) $page['title'],
                'path' => (string) ($page['path'] ?? '—'),
                'locale' => (string) $page['locale'],
                'status' => (string) $page['status'],
                'revision' => $page['revision'] !== null ? 'r'.$page['revision'] : ($page['draftVersion'] !== null ? 'd'.$page['draftVersion'] : '—'),
            ];
        }

        return $rows;
    }
}
