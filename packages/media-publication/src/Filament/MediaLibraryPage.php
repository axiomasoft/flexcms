<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\RevokeGrant;
use FlexCMS\MediaPublication\SourceLibrary;
use FlexCMS\MediaPublication\SourceUpload;
use FlexCMS\MediaPublication\StoreSource;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class MediaLibraryPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'media';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?int $navigationSort = 20;

    protected string $view = 'media-admin::filament.media-library-page';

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
        return __('admin.media.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.media.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload')
                ->label(__('admin.media.actions.upload'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalHeading(__('admin.media.actions.upload'))
                ->schema([
                    FileUpload::make('file')
                        ->label(__('admin.media.fields.file'))
                        ->image()
                        ->maxSize(5120)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $file = $data['file'] ?? null;
                    if (is_string($file)) {
                        $bytes = Storage::disk('local')->get($file) ?? '';
                        $name = basename($file);
                    } elseif (is_object($file) && method_exists($file, 'get') && method_exists($file, 'getClientOriginalName')) {
                        $bytes = (string) $file->get();
                        $name = (string) $file->getClientOriginalName();
                    } else {
                        return;
                    }

                    app(StoreSource::class)->handle(
                        app(SiteScope::class),
                        app(Viewer::class),
                        new SourceUpload((string) Str::uuid(), 'attachment', $name, $bytes),
                    );

                    Notification::make()
                        ->success()
                        ->title(__('admin.media.messages.uploaded'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('fileId')
                    ->label(__('admin.media.columns.filename'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('version')
                    ->label(__('admin.pages.columns.version'))
                    ->badge(),
                TextColumn::make('visibility')
                    ->label(__('admin.media.columns.visibility'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'granted' ? 'success' : 'gray')
                    ->formatStateUsing(static fn (string $state): string => __('admin.media.statuses.'.$state)),
            ])
            ->recordActions([
                Action::make('uses')
                    ->label(__('admin.media.grants'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(__('admin.media.grants'))
                    ->modalContent(function (array $record): Htmlable {
                        $uses = app(SourceLibrary::class)->uses(
                            app(SiteScope::class),
                            app(Viewer::class),
                            (string) ($record['fileId'] ?? ''),
                        );

                        return view('media-admin::filament.media-uses-modal', ['uses' => $uses]);
                    })
                    ->modalSubmitAction(false),
                Action::make('revoke')
                    ->label(__('admin.media.actions.revoke_grant'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        $scope = app(SiteScope::class);
                        $viewer = app(Viewer::class);
                        $fileId = (string) ($record['fileId'] ?? '');
                        $uses = app(SourceLibrary::class)->uses($scope, $viewer, $fileId);
                        $grant = $uses[0]['grant'] ?? null;
                        if (! is_array($grant) || ! isset($grant['id'], $grant['version'])) {
                            Notification::make()
                                ->warning()
                                ->title(__('admin.common.labels.none'))
                                ->send();

                            return;
                        }

                        app(RevokeGrant::class)->handle(
                            $scope,
                            $viewer,
                            new GrantRef((string) $grant['id'], (int) $grant['version']),
                            'admin-revoke-'.Str::uuid(),
                            true,
                        );

                        Notification::make()
                            ->success()
                            ->title(__('admin.media.messages.grant_revoked'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.media.plural_label'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $page = app(SourceLibrary::class)->page(app(SiteScope::class), app(Viewer::class));
        $rows = [];

        foreach ($page['items'] as $item) {
            $id = (string) $item['fileId'];
            $rows[$id] = [
                'fileId' => $id,
                'version' => 'v'.(string) $item['version'],
                'visibility' => $item['thumbnail'] !== null ? 'granted' : 'private',
            ];
        }

        return $rows;
    }
}
