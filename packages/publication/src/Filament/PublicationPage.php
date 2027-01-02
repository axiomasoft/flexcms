<?php

declare(strict_types=1);

namespace Flex\Publication\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Scheduling\Contracts\WakeupReader;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\ChangeSet;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Filament\Clusters\PublicationCluster;
use Flex\Publication\Internal\DocumentNames;
use Flex\Publication\Internal\ReleaseDefaults;
use Flex\Publication\Operations\ScheduleReleaseOperation;
use Flex\Publication\PublicationManager;
use Flex\Publication\Scheduling\ScheduledReleaseHandler;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Session;
use Throwable;

final class PublicationPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    #[\Override]
    protected static ?string $cluster = PublicationCluster::class;

    #[\Override]
    protected static ?string $slug = 'releases';

    protected static ?string $azguardKey = 'publication.releases';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    #[\Override]
    protected static ?int $navigationSort = 10;

    #[\Override]
    protected string $view = 'publication-admin::filament.publication-page';

    private ?Manifest $cachedActiveManifest = null;

    private bool $activeManifestLoaded = false;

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
        if (! $scope instanceof ExecutionContext) {
            return ['releaseNo' => null, 'generation' => null, 'theme' => null, 'release' => null, 'pagesCount' => 0];
        }

        $manifest = $this->activeManifest($scope);

        return [
            'releaseNo' => $manifest?->releaseNo,
            'generation' => $manifest?->releaseNo,
            'theme' => $manifest?->theme,
            'release' => $manifest?->release,
            'pagesCount' => $manifest instanceof Manifest ? count($manifest->documents) : 0,
        ];
    }

    /**
     * @return array{
     *     hasChanges: bool,
     *     domain: ?array{from: string, to: string},
     *     localesAdded: list<string>,
     *     localesRemoved: list<string>,
     *     error: ?string,
     * }
     */
    public function pendingSiteChanges(): array
    {
        $scope = $this->resolveScope();
        if (! $scope instanceof ExecutionContext) {
            return ['hasChanges' => false, 'domain' => null, 'localesAdded' => [], 'localesRemoved' => [], 'error' => null];
        }

        return app(ReleaseDefaults::class)->pendingSiteChanges($scope, $this->activeManifest($scope));
    }

    /**
     * Computes unreleased revision diff between current head manifest and latest sealed content revisions.
     *
     * @return array{
     *     revisions: array<string, array<string, int>>,
     *     added: int,
     *     updated: int,
     *     removed: int,
     *     unchanged: int,
     *     pendingCount: int
     * }
     */
    public function computePendingImpact(): array
    {
        $scope = $this->resolveScope();
        if (! $scope instanceof ExecutionContext) {
            return ['revisions' => [], 'added' => 0, 'updated' => 0, 'removed' => 0, 'unchanged' => 0, 'pendingCount' => 0];
        }

        $base = $this->activeManifest($scope);
        $baseDocs = $base instanceof Manifest ? $base->documents : [];
        $revisions = $baseDocs;
        if (app()->bound(DocumentRepository::class)) {
            $appDocuments = app(DocumentRepository::class);
            $latest = $appDocuments->latestPageRevisions($scope, sealedOnly: true);
            if (app()->bound(ReleaseDefaults::class)) {
                try {
                    $enabledSet = array_fill_keys(app(ReleaseDefaults::class)->locales($scope, $base), true);
                    $filtered = [];
                    foreach ($latest as $nodeId => $locales) {
                        foreach ($locales as $locale => $rev) {
                            if (isset($enabledSet[$locale])) {
                                $filtered[$nodeId][$locale] = $rev;
                            }
                        }
                    }
                    $latest = $filtered;
                } catch (PublicationException) {
                    // Leave unfiltered so PublishRelease surfaces the invalid site locale explicitly.
                }
            }
            $revisions = DocumentNames::merge($appDocuments, $scope, $baseDocs, $latest);
        }

        $summary = ImpactPreviewSlideOver::summarize($baseDocs, $revisions);

        return ['revisions' => $revisions] + $summary;
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        $impact = $this->computePendingImpact();

        return [
            ImpactPreviewSlideOver::make(
                pendingCount: $impact['pendingCount'],
                summary: $impact,
            ),
            Action::make('publish')
                ->label(self::trans('admin.publication.actions.publish_now'))
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading(self::trans('admin.publication.actions.publish_now'))
                ->schema([
                    TextInput::make('theme')
                        ->label('Theme')
                        ->default(fn (): ?string => $this->currentSummary()['theme']),
                ])
                ->action(function (array $data): void {
                    $scope = $this->resolveScope();
                    if (! $scope instanceof ExecutionContext) {
                        return;
                    }
                    $rows = app(ReleaseRepository::class);
                    $base = $rows->load($scope, $rows->head($scope));
                    $rawTheme = $data['theme'] ?? null;
                    $theme = is_string($rawTheme) ? trim($rawTheme) : '';

                    $revisions = $this->computePendingImpact()['revisions'];

                    if ($revisions === []) {
                        Notification::make()
                            ->warning()
                            ->title(self::trans('admin.publication.messages.no_changes'))
                            ->send();

                        return;
                    }

                    $changes = new ChangeSet($base?->releaseNo, $revisions, theme: $theme === '' ? null : $theme);
                    $viewer = app()->bound(Guard::class) ? app(Guard::class)->user() : null;
                    if (! $viewer instanceof Principal) {
                        return;
                    }
                    try {
                        app(PublicationManager::class)->publishChanges($scope, $viewer, $changes, Session::getId());
                    } catch (PublicationException $e) {
                        self::notifyPublicationFailure($e);

                        return;
                    }

                    $this->activeManifestLoaded = false;

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.publication.messages.published'))
                        ->send();
                }),
            Action::make('schedule')
                ->label(self::trans('admin.publication.actions.schedule'))
                ->icon(Heroicon::OutlinedClock)
                ->color('gray')
                ->visible(static fn (): bool => app()->bound(ScheduledReleasePlanner::class))
                ->modalHeading(self::trans('admin.publication.actions.schedule'))
                ->schema([
                    TextInput::make('fireAt')
                        ->label(self::trans('admin.publication.scheduled.fire_at').' ('.$this->siteTimezone().')')
                        ->type('datetime-local')
                        ->required(),
                    Toggle::make('withdraw')
                        ->label(self::trans('admin.publication.scheduled.withdraw'))
                        ->default(false),
                    TextInput::make('documentId')
                        ->label(self::trans('admin.publication.scheduled.document_id')),
                    TextInput::make('theme')
                        ->label('Theme'),
                ])
                ->action(function (array $data): void {
                    $scope = $this->resolveScope();
                    $viewer = app()->bound(Guard::class) ? app(Guard::class)->user() : null;
                    if (! $scope instanceof ExecutionContext || ! $viewer instanceof Principal) {
                        return;
                    }

                    $rawAt = $data['fireAt'] ?? null;
                    $rawDoc = $data['documentId'] ?? null;
                    $rawTheme = $data['theme'] ?? null;
                    $withdraw = ($data['withdraw'] ?? false) === true;

                    try {
                        $result = app(ScheduleReleaseOperation::class)->handle(
                            ctx: $scope,
                            actor: $viewer,
                            at: is_string($rawAt) ? $rawAt : null,
                            documentId: is_string($rawDoc) && trim($rawDoc) !== '' ? trim($rawDoc) : null,
                            withdraw: $withdraw,
                            theme: is_string($rawTheme) && trim($rawTheme) !== '' ? trim($rawTheme) : null,
                            timezone: $this->siteTimezone(),
                        );
                    } catch (PublicationException $e) {
                        Notification::make()
                            ->danger()
                            ->title($e->getMessage())
                            ->send();

                        return;
                    }

                    if (($result['status'] ?? null) === 'created') {
                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.publication.messages.scheduled'))
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->warning()
                        ->title(self::trans('admin.publication.messages.scheduled').' ('.(is_string($result['status'] ?? null) ? $result['status'] : 'existing').')')
                        ->send();
                }),
        ];
    }

    /**
     * @return list<array{requestKey: string, kind: string, withdraw: bool, documentId: ?string, fireAt: string, status: string}>
     */
    public function scheduledReleases(): array
    {
        $scope = $this->resolveScope();
        if (! $scope instanceof ExecutionContext || ! app()->bound(ScheduledReleasePlanner::class) || ! app()->bound(WakeupReader::class)) {
            return [];
        }

        $tz = new DateTimeZone($this->siteTimezone());
        $items = app(ScheduledReleasePlanner::class)->listScheduled($scope);
        $rows = [];
        foreach ($items as $item) {
            $docId = $item->payload['documentId'] ?? null;
            $rows[] = [
                'requestKey' => $item->requestKey,
                'kind' => $item->kind,
                'withdraw' => $item->kind === ScheduledReleaseHandler::KIND_UNPUBLISH,
                'documentId' => is_string($docId) && $docId !== '' ? $docId : null,
                'fireAt' => $item->fireAt->setTimezone($tz)->format('Y-m-d H:i'),
                'status' => $item->status,
            ];
        }

        return $rows;
    }

    public function cancelScheduled(string $requestKey, bool $withdraw = false): void
    {
        $scope = $this->resolveScope();
        $viewer = app()->bound(Guard::class) ? app(Guard::class)->user() : null;
        if (! $scope instanceof ExecutionContext || ! $viewer instanceof Principal) {
            return;
        }

        try {
            $result = app(ScheduleReleaseOperation::class)->handle(
                ctx: $scope,
                actor: $viewer,
                withdraw: $withdraw,
                cancelRequestKey: $requestKey,
            );
        } catch (PublicationException $e) {
            Notification::make()
                ->danger()
                ->title($e->getMessage())
                ->send();

            return;
        }

        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if (in_array($status, ['cancelled', 'cancel-requested'], true)) {
            Notification::make()
                ->success()
                ->title(self::trans('admin.publication.messages.schedule_cancelled'))
                ->send();

            return;
        }

        Notification::make()
            ->warning()
            ->title(self::trans('admin.publication.messages.schedule_cancelled').($status !== '' ? " ({$status})" : ''))
            ->send();
    }

    public function siteTimezone(): string
    {
        $configured = app()->bound(ConfigRepository::class)
            ? app(ConfigRepository::class)->get('app.timezone')
            : null;
        if (! is_string($configured) || $configured === '') {
            return 'UTC';
        }

        try {
            new DateTimeZone($configured);

            return $configured;
        } catch (Throwable) {
            return 'UTC';
        }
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
                        if (! $scope instanceof ExecutionContext || ! $viewer instanceof Principal) {
                            return;
                        }
                        $rows = app(ReleaseRepository::class);
                        $base = $rows->load($scope, $rows->head($scope));
                        $rawTarget = $record['releaseNo'] ?? null;
                        $targetNum = is_int($rawTarget) ? $rawTarget : (is_string($rawTarget) ? (int) $rawTarget : 0);
                        $source = $rows->load($scope, new ReleaseRef($scope->installationId, $scope->scope->scopeId, $targetNum));

                        if (! $base instanceof Manifest || ! $source instanceof Manifest || $source->releaseNo >= $base->releaseNo) {
                            return;
                        }

                        try {
                            app(PublicationManager::class)->rollbackTo(
                                scope: $scope,
                                viewer: $viewer,
                                targetReleaseNo: $source->releaseNo,
                                sessionId: Session::getId(),
                            );
                        } catch (PublicationException $e) {
                            self::notifyPublicationFailure($e);

                            return;
                        }

                        $this->activeManifestLoaded = false;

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
        if (! $scope instanceof ExecutionContext) {
            return [];
        }
        $rows = app(ReleaseRepository::class);
        $head = $rows->head($scope);
        $out = [];

        foreach ($rows->listReleases($scope) as $item) {
            $rawRel = $item['release_no'] ?? null;
            $rel = is_int($rawRel) ? $rawRel : (is_string($rawRel) ? (int) $rawRel : 0);
            $manifest = $rows->load($scope, new ReleaseRef($scope->installationId, $scope->scope->scopeId, $rel));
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

    private function activeManifest(ExecutionContext $scope): ?Manifest
    {
        if (! $this->activeManifestLoaded) {
            $rows = app(ReleaseRepository::class);
            $head = $rows->head($scope);
            $this->cachedActiveManifest = $head->releaseNo === null ? null : $rows->load($scope, $head);
            $this->activeManifestLoaded = true;
        }

        return $this->cachedActiveManifest;
    }

    private static function notifyPublicationFailure(PublicationException $exception): void
    {
        $body = null;
        $pages = $exception->details['pages'] ?? null;
        if (is_array($pages) && $pages !== []) {
            $formatted = [];
            foreach ($pages as $page) {
                if (! is_array($page)) {
                    continue;
                }
                $nodeId = is_string($page['nodeId'] ?? null) ? $page['nodeId'] : '';
                $locale = is_string($page['locale'] ?? null) ? $page['locale'] : '';
                $slug = is_string($page['slug'] ?? null) ? $page['slug'] : '';
                $formatted[] = $slug !== '' ? "{$nodeId} ({$locale}: {$slug})" : "{$nodeId} ({$locale})";
            }
            if ($formatted !== []) {
                $body = implode(', ', $formatted);
            }
        }

        $notification = Notification::make()
            ->danger()
            ->title($exception->getMessage());
        if ($body !== null) {
            $notification->body($body);
        }
        $notification->send();
    }

    private function resolveScope(): ?ExecutionContext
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
