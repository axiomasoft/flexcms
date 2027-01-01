<?php

declare(strict_types=1);

namespace Flex\Media\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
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
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Data\AssetPlacementUse;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Registries\NavigationRegistry;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

final class MediaLibraryPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    #[\Override]
    protected static ?string $slug = 'media';

    protected static ?string $azguardKey = 'media';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    #[\Override]
    protected static ?int $navigationSort = 20;

    #[\Override]
    protected string $view = 'flexcms-media::filament.media-library-page';

    public string $activeFolder = 'all';

    public ?string $selectedFileId = null;

    public float $focalX = 0.5;

    public float $focalY = 0.5;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public function setFocalPoint(float $x, float $y): void
    {
        $this->focalX = max(0.0, min(1.0, $x));
        $this->focalY = max(0.0, min(1.0, $y));

        if (
            $this->selectedFileId !== null
            && $this->selectedFileId !== ''
            && app()->bound(AssetManager::class)
            && app()->bound(ExecutionContext::class)
        ) {
            app(AssetManager::class)->setFocalPoint(
                app(ExecutionContext::class),
                $this->selectedFileId,
                $this->focalX,
                $this->focalY,
            );
        }
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.media.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.media.plural_label');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload')
                ->label(self::trans('admin.media.actions.upload'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalHeading(self::trans('admin.media.actions.upload'))
                ->schema([
                    FileUpload::make('file')
                        ->label(self::trans('admin.media.fields.file'))
                        ->image()
                        ->maxSize(10240)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $file = $data['file'] ?? null;
                    if (is_string($file)) {
                        $bytes = Storage::disk('local')->get($file) ?? '';
                        $name = basename($file);
                    } elseif (is_object($file) && method_exists($file, 'get') && method_exists($file, 'getClientOriginalName')) {
                        $rawBytes = $file->get();
                        $rawName = $file->getClientOriginalName();
                        $bytes = is_string($rawBytes) ? $rawBytes : '';
                        $name = is_string($rawName) ? $rawName : '';
                    } else {
                        return;
                    }

                    app(MediaPicker::class)->upload(
                        app(ExecutionContext::class),
                        new AssetUpload(
                            requestKey: (string) Str::uuid(),
                            originalName: $name,
                            bytes: $bytes,
                        ),
                    );

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.media.messages.uploaded'))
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
                    ->label(self::trans('admin.media.columns.filename'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('version')
                    ->label(self::trans('admin.pages.columns.version'))
                    ->badge(),
                TextColumn::make('visibility')
                    ->label(self::trans('admin.media.columns.visibility'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'public' ? 'success' : 'gray'),
            ])
            ->recordActions([
                Action::make('uses')
                    ->label(self::trans('admin.media.grants'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(self::trans('admin.media.grants'))
                    ->modalContent(function (array $record): Htmlable {
                        $fileId = is_string($record['fileId'] ?? null) ? $record['fileId'] : '';
                        $uses = array_map(
                            static fn (AssetPlacementUse $use): array => $use->toLegacyArray(),
                            app(MediaPicker::class)->uses(app(ExecutionContext::class), $fileId),
                        );
                        $content = View::file(__DIR__.'/../../resources/views/filament/media-uses-modal.blade.php', ['uses' => $uses]);
                        if (! $content instanceof Htmlable) {
                            throw new \LogicException('Expected Htmlable view.');
                        }

                        return $content;
                    })
                    ->modalSubmitAction(false),
                Action::make('revoke')
                    ->label(self::trans('admin.media.actions.revoke_grant'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (array $record): void {
                        $ctx = app(ExecutionContext::class);
                        $fileId = is_string($record['fileId'] ?? null) ? $record['fileId'] : '';
                        app(RevokeAsset::class)->revoke($ctx, $fileId, 'admin_revoke');

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.media.messages.grant_revoked'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.media.plural_label'));
    }

    /** @return array<string, array{fileId: string, version: string, visibility: string}> */
    private function loadRecords(): array
    {
        $page = app(MediaPicker::class)->page(app(ExecutionContext::class));
        $folder = trim($this->activeFolder);
        $rows = [];

        foreach ($page->items as $item) {
            if (
                $folder !== ''
                && $folder !== 'all'
                && $item->visibility !== $folder
                && ! str_starts_with($item->fileId, $folder.'/')
            ) {
                continue;
            }
            $rows[$item->fileId] = [
                'fileId' => $item->fileId,
                'version' => 'v'.$item->version,
                'visibility' => $item->visibility,
            ];
        }

        return $rows;
    }

    private static function trans(string $key): string
    {
        $translated = __($key);

        return is_string($translated) ? $translated : $key;
    }
}
