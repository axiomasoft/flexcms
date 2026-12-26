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
use Illuminate\Contracts\Support\Htmlable;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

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

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.site');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.publication.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.publication.plural_label');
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
            'pagesCount' => count($manifest?->nodes ?? []),
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label(__('admin.publication.actions.publish_now'))
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading(__('admin.publication.actions.publish_now'))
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
                    $theme = trim((string) ($data['theme'] ?? ($base?->theme ?? 'agency')));

                    if ($base === null) {
                        Notification::make()
                            ->warning()
                            ->title(__('admin.publication.messages.no_changes'))
                            ->send();

                        return;
                    }

                    $reserved = app()->bound(ReservedSubtreeRegistry::class)
                        ? app(ReservedSubtreeRegistry::class)->all()
                        : [];
                    $changes = new ChangeSet(
                        baseGeneration: $base->generation,
                        nodes: $base->nodes,
                        snapshots: $base->snapshots,
                        grants: [],
                        theme: $theme,
                        release: $base->release,
                        reservedSubtrees: $reserved,
                        supportedLocales: $base->supportedLocales,
                    );
                    $candidate = app(PreparePublication::class)->handle($scope, $viewer, $changes, session()->getId());
                    app(Publish::class)->handle($scope, $viewer, PublishInput::fromCandidate($candidate, bin2hex(random_bytes(24))));

                    Notification::make()
                        ->success()
                        ->title(__('admin.publication.messages.published'))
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
                    ->label(__('admin.publication.columns.generation'))
                    ->badge()
                    ->color('primary'),
                TextColumn::make('release_id')
                    ->label(__('admin.publication.columns.release_id'))
                    ->copyable(),
                TextColumn::make('status')
                    ->label(__('admin.publication.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'active' ? 'success' : 'gray')
                    ->formatStateUsing(static fn (string $state): string => __('admin.publication.statuses.'.$state)),
                TextColumn::make('pages_count')
                    ->label(__('admin.publication.columns.pages_count')),
                TextColumn::make('published_at')
                    ->label(__('admin.publication.columns.published_at')),
            ])
            ->recordActions([
                Action::make('rollback')
                    ->label(__('admin.publication.actions.rollback'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') !== 'active')
                    ->action(function (array $record): void {
                        $scope = app(SiteScope::class);
                        $viewer = app(Viewer::class);
                        $rows = app(GenerationRepository::class);
                        $base = $rows->load($scope, $rows->head($scope));
                        $targetNum = (int) ($record['generationNumber'] ?? 0);
                        $source = $rows->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $targetNum));

                        if ($base === null || $source === null || $source->generation >= $base->generation) {
                            return;
                        }

                        $this->rollbackTo($scope, $viewer, $base, $source);

                        Notification::make()
                            ->success()
                            ->title(__('admin.publication.messages.rolled_back'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.publication.history'));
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
            nodes: $source->nodes,
            snapshots: $source->snapshots,
            grants: [],
            theme: $source->theme,
            release: $source->release,
            purpose: 'rollback',
            reservedSubtrees: $reserved,
            supportedLocales: $base->supportedLocales,
            withdrawals: $removed,
        );
        $candidate = app(PreparePublication::class)->handle($scope, $viewer, $changes, session()->getId());
        app(Publish::class)->handle($scope, $viewer, PublishInput::fromCandidate($candidate, bin2hex(random_bytes(24))));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadGenerations(): array
    {
        $scope = app(SiteScope::class);
        $rows = app(GenerationRepository::class);
        $head = $rows->head($scope);
        $out = [];

        foreach ($rows->listGenerations($scope) as $item) {
            $gen = (int) ($item['generation'] ?? 0);
            $manifest = $rows->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $gen));
            $out['g'.$gen] = [
                'generationNumber' => $gen,
                'generation' => 'g'.$gen,
                'release_id' => (string) ($manifest?->release ?? ($item['release'] ?? '—')),
                'status' => $gen === $head->generation ? 'active' : 'superseded',
                'pages_count' => count($manifest?->nodes ?? []),
                'published_at' => (string) ($item['created_at'] ?? '—'),
            ];
        }

        return $out;
    }
}
