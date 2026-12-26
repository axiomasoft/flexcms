<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\ChangeSet;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\PreparePublication;
use FlexCMS\Publication\Publish;
use FlexCMS\Publication\ReservedSubtreeRegistry;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\Session;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class PublicationPage extends Page implements HasTable, RequiresSiteRight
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

    /** @return array{generation: ?int, theme: ?string, release: ?string, pagesCount: int} */
    public function currentSummary(): array
    {
        if (! app()->bound(SiteScope::class)) {
            return ['generation' => null, 'theme' => null, 'release' => null, 'pagesCount' => 0];
        }

        $scope = app(SiteScope::class);
        $rows = app(GenerationRepository::class);
        $head = $rows->head($scope);
        $manifest = $head->generation === null ? null : $rows->load($scope, $head);

        return [
            'generation' => $manifest?->generation,
            'theme' => $manifest?->theme,
            'release' => $manifest?->release,
            'pagesCount' => $manifest instanceof Manifest ? count($manifest->nodes) : 0,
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
                    $scope = app(SiteScope::class);
                    $viewer = app(Viewer::class);
                    $rows = app(GenerationRepository::class);
                    $base = $rows->load($scope, $rows->head($scope));

                    if (! $base instanceof Manifest) {
                        Notification::make()
                            ->warning()
                            ->title(self::trans('admin.publication.messages.no_changes'))
                            ->send();

                        return;
                    }

                    $rawTheme = $data['theme'] ?? null;
                    $theme = trim(is_string($rawTheme) ? $rawTheme : $base->theme);

                    $reserved = app()->bound(ReservedSubtreeRegistry::class)
                        ? app(ReservedSubtreeRegistry::class)->all()
                        : [];
                    $changes = new ChangeSet(
                        baseGeneration: $base->generation,
                        revisions: $base->nodes,
                        snapshots: $base->snapshots,
                        grants: [],
                        theme: $theme,
                        release: $base->release,
                        reservedSubtrees: $reserved,
                        supportedLocales: $base->supportedLocales,
                    );
                    $candidate = app(PreparePublication::class)->handle($scope, $viewer, $changes, Session::getId());
                    app(Publish::class)->handle($scope, $viewer, PublishInput::fromCandidate($candidate, bin2hex(random_bytes(24))));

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
            ->records(fn (): array => $this->loadGenerations())
            ->columns([
                TextColumn::make('generation')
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
                        $scope = app(SiteScope::class);
                        $viewer = app(Viewer::class);
                        $rows = app(GenerationRepository::class);
                        $base = $rows->load($scope, $rows->head($scope));
                        $rawTarget = $record['generationNumber'] ?? null;
                        $targetNum = is_int($rawTarget) ? $rawTarget : (is_string($rawTarget) ? (int) $rawTarget : 0);
                        $source = $rows->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $targetNum));

                        if (! $base instanceof Manifest || ! $source instanceof Manifest || $source->generation >= $base->generation) {
                            return;
                        }

                        $this->rollbackTo($scope, $viewer, $base, $source);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.publication.messages.rolled_back'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.publication.history'));
    }

    private function rollbackTo(SiteScope $scope, Viewer $viewer, Manifest $base, Manifest $source): void
    {
        $removed = [];
        foreach ($base->nodes as $id => $locales) {
            foreach (array_diff_key($locales, $source->nodes[$id] ?? []) as $locale => $revision) {
                $removed[$id][$locale] = $revision;
            }
        }
        $reserved = app()->bound(ReservedSubtreeRegistry::class)
            ? app(ReservedSubtreeRegistry::class)->all()
            : [];
        $changes = new ChangeSet(
            baseGeneration: $base->generation,
            revisions: $source->nodes,
            snapshots: $source->snapshots,
            grants: [],
            theme: $source->theme,
            release: $source->release,
            purpose: 'rollback',
            reservedSubtrees: $reserved,
            supportedLocales: $base->supportedLocales,
            withdrawals: $removed,
        );
        $candidate = app(PreparePublication::class)->handle($scope, $viewer, $changes, Session::getId());
        app(Publish::class)->handle($scope, $viewer, PublishInput::fromCandidate($candidate, bin2hex(random_bytes(24))));
    }

    /** @return array<string, array{generationNumber: int, generation: string, release_id: string, status: string, pages_count: int, published_at: string}> */
    private function loadGenerations(): array
    {
        $scope = app(SiteScope::class);
        $rows = app(GenerationRepository::class);
        $head = $rows->head($scope);
        $out = [];

        foreach ($rows->listGenerations($scope) as $item) {
            $rawGen = $item['generation'] ?? null;
            $gen = is_int($rawGen) ? $rawGen : (is_string($rawGen) ? (int) $rawGen : 0);
            $manifest = $rows->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $gen));
            $fallbackRelease = is_string($item['release'] ?? null) ? $item['release'] : '—';
            $publishedAt = is_string($item['created_at'] ?? null) ? $item['created_at'] : '—';
            $out['g'.$gen] = [
                'generationNumber' => $gen,
                'generation' => 'g'.$gen,
                'release_id' => $manifest instanceof Manifest ? $manifest->release : $fallbackRelease,
                'status' => $gen === $head->generation ? 'active' : 'superseded',
                'pages_count' => $manifest instanceof Manifest ? count($manifest->nodes) : 0,
                'published_at' => $publishedAt,
            ];
        }

        return $out;
    }

    private static function trans(string $key): string
    {
        $translated = __($key);

        return is_string($translated) ? $translated : $key;
    }
}
