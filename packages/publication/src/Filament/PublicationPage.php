<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use BackedEnum;
use CoreX\Context\ExecutionContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\ReleaseRef;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Internal\ScopeContext;
use FlexCMS\Publication\PublicationManager;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Session;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class PublicationPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'publication';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 10;

    protected string $view = 'publication-admin::filament.publication-page';

    public static function siteRight(): string
    {
        return 'publish';
    }

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.site');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.publication.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.publication.plural_label');
    }

    /** @return array{releaseNo: ?int, generation: ?int, theme: ?string, release: ?string, pagesCount: int} */
    public function currentSummary(): array
    {
        $scope = $this->resolveScope();
        if ($scope === null) {
            return ['releaseNo' => null, 'generation' => null, 'theme' => null, 'release' => null, 'pagesCount' => 0];
        }

        $rows = app(ReleaseRepository::class);
        $head = $rows->head($scope);
        $manifest = $head->releaseNo === null ? null : $rows->load($scope, $head);

        return [
            'releaseNo' => $manifest?->releaseNo,
            'generation' => $manifest?->releaseNo,
            'theme' => $manifest?->theme,
            'release' => $manifest?->release,
            'pagesCount' => $manifest instanceof Manifest ? count($manifest->documents) : 0,
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label(self::trans('admin.publication.actions.publish_now'))
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading(self::trans('admin.publication.actions.publish_now'))
                ->schema([
                    TextInput::make('theme')
                        ->label('Theme')
                        ->default(fn (): string => $this->currentSummary()['theme'] ?? 'agency')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $scope = $this->resolveScope();
                    if ($scope === null) {
                        return;
                    }
                    $rows = app(ReleaseRepository::class);
                    $base = $rows->load($scope, $rows->head($scope));
                    $rawTheme = $data['theme'] ?? null;
                    $theme = trim(is_string($rawTheme) ? $rawTheme : ($base instanceof Manifest ? $base->theme : 'agency'));

                    $revisions = $base instanceof Manifest ? $base->documents : [];
                    if ($base === null && app()->bound(DocumentRepository::class)) {
                        $documents = app(DocumentRepository::class);
                        foreach (ContentBridge::pageKeys($documents, $scope) as $pageKey) {
                            $latest = ContentBridge::latestRevisionNumber($documents, $scope, $pageKey);
                            if ($latest > 0) {
                                $revisions[$pageKey->nodeId][$pageKey->locale] = $latest;
                            }
                        }
                    }

                    if ($revisions === []) {
                        Notification::make()
                            ->warning()
                            ->title(self::trans('admin.publication.messages.no_changes'))
                            ->send();

                        return;
                    }

                    $reserved = app()->bound(ReservedSubtreeRegistry::class)
                        ? app(ReservedSubtreeRegistry::class)->all()
                        : [];
                    $changes = new ChangeSet(
                        baseGeneration: $base instanceof Manifest ? $base->releaseNo : null,
                        revisions: $revisions,
                        snapshots: $base instanceof Manifest ? $base->snapshots : [],
                        grants: [],
                        theme: $theme,
                        release: $base instanceof Manifest ? $base->release : 'b1',
                        reservedSubtrees: $reserved,
                        supportedLocales: $base instanceof Manifest ? $base->supportedLocales : ['ru'],
                    );
                    $viewer = app()->bound(Guard::class) ? app(Guard::class)->user() : null;
                    if (! is_object($viewer)) {
                        return;
                    }
                    app(PublicationManager::class)->publishChanges($scope, $viewer, $changes, Session::getId());

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.publication.messages.published'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadReleases())
            ->columns([
                TextColumn::make('release')
                    ->label(self::trans('admin.publication.columns.generation'))
                    ->badge()
                    ->color('primary'),
                TextColumn::make('release_id')
                    ->label(self::trans('admin.publication.columns.release_id'))
                    ->copyable(),
                TextColumn::make('status')
                    ->label(self::trans('admin.publication.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(static fn (string $state): string => self::trans('admin.publication.statuses.'.$state)),
                TextColumn::make('pages_count')
                    ->label(self::trans('admin.publication.columns.pages_count')),
                TextColumn::make('published_at')
                    ->label(self::trans('admin.publication.columns.published_at')),
            ])
            ->recordActions([
                Action::make('rollback')
                    ->label(self::trans('admin.publication.actions.rollback'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') !== 'active')
                    ->action(function (array $record): void {
                        $scope = $this->resolveScope();
                        $viewer = app()->bound(Guard::class) ? app(Guard::class)->user() : null;
                        if ($scope === null || ! is_object($viewer)) {
                            return;
                        }
                        $rows = app(ReleaseRepository::class);
                        $base = $rows->load($scope, $rows->head($scope));
                        $rawTarget = $record['releaseNo'] ?? null;
                        $targetNum = is_int($rawTarget) ? $rawTarget : (is_string($rawTarget) ? (int) $rawTarget : 0);
                        $ctx = ScopeContext::from($scope);
                        $source = $rows->load($scope, new ReleaseRef($ctx->installationId, $ctx->siteId, $targetNum));

                        if (! $base instanceof Manifest || ! $source instanceof Manifest || $source->releaseNo >= $base->releaseNo) {
                            return;
                        }

                        app(PublicationManager::class)->rollbackTo(
                            scope: $scope,
                            viewer: $viewer,
                            targetReleaseNo: $source->releaseNo,
                            sessionId: Session::getId(),
                        );

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.publication.messages.rolled_back'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.publication.history'));
    }

    /** @return array<string, array{releaseNo: int, release: string, release_id: string, status: string, pages_count: int, published_at: string}> */
    private function loadReleases(): array
    {
        $scope = $this->resolveScope();
        if ($scope === null) {
            return [];
        }
        $ctx = ScopeContext::from($scope);
        $rows = app(ReleaseRepository::class);
        $head = $rows->head($scope);
        $out = [];

        foreach ($rows->listReleases($scope) as $item) {
            $rawRel = $item['release_no'] ?? null;
            $rel = is_int($rawRel) ? $rawRel : (is_string($rawRel) ? (int) $rawRel : 0);
            $manifest = $rows->load($scope, new ReleaseRef($ctx->installationId, $ctx->siteId, $rel));
            $fallbackRelease = is_string($item['release'] ?? null) ? $item['release'] : '—';
            $publishedAt = is_string($item['created_at'] ?? null) ? $item['created_at'] : '—';
            $out['r'.$rel] = [
                'releaseNo' => $rel,
                'release' => 'r'.$rel,
                'release_id' => $manifest instanceof Manifest ? $manifest->release : $fallbackRelease,
                'status' => $rel === $head->releaseNo ? 'active' : 'superseded',
                'pages_count' => $manifest instanceof Manifest ? count($manifest->documents) : 0,
                'published_at' => $publishedAt,
            ];
        }

        return $out;
    }

    private function resolveScope(): ?object
    {
        if (app()->bound(ExecutionContext::class)) {
            return app(ExecutionContext::class);
        }

        return null;
    }

    private static function trans(string $key): string
    {
        $translated = __($key);

        return is_string($translated) ? $translated : $key;
    }
}
