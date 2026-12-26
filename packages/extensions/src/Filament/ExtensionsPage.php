<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Extensions\Catalog;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\RequestInstall;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class ExtensionsPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'extensions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 10;

    protected string $view = 'extensions::filament.extensions-page';

    public static function siteRight(): string
    {
        return 'panel';
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.extensions');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.extensions.navigation');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.extensions.plural_label');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('package')
                    ->label(__('admin.extensions.columns.package'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('version')
                    ->label(__('admin.extensions.columns.version'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(__('admin.extensions.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        'enabled' => 'success',
                        'disabled' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(static fn (string $state): string => __('admin.extensions.statuses.'.$state)),
            ])
            ->recordActions([
                Action::make('install')
                    ->label(__('admin.extensions.actions.install'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') !== 'enabled')
                    ->action(function (array $record): void {
                        $this->dispatchPackageAction('install', $record);

                        Notification::make()
                            ->success()
                            ->title(__('admin.extensions.messages.installed'))
                            ->send();
                    }),
                Action::make('disable')
                    ->label(__('admin.extensions.actions.disable'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') === 'enabled')
                    ->action(function (array $record): void {
                        $this->dispatchPackageAction('disable', $record);

                        Notification::make()
                            ->success()
                            ->title(__('admin.extensions.messages.disabled'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.extensions.plural_label'));
    }

    /** @param array<string, mixed> $record */
    private function dispatchPackageAction(string $action, array $record): void
    {
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        $payload = [
            'action' => $action,
            'identity' => auth()->user()?->getAuthIdentifier(),
            'purchase' => (string) ($record['purchase'] ?? ''),
            'package' => (string) ($record['package'] ?? ''),
            'version' => $record['versionRaw'] ?? '',
            'expected' => (int) ($record['expected'] ?? 0),
            'digest' => (string) ($record['digest'] ?? ''),
            'release' => app(InstallationMarkerReader::class)->activeRelease($site->installationId),
            'generation' => $action === 'disable' && app()->bound(PublicationHeadReader::class)
                ? app(PublicationHeadReader::class)->currentGeneration($site)
                : null,
            'operation' => (string) Str::uuid(),
        ];

        $command = $action === 'install' ? RequestInstall::class : DisablePackageAction::class;
        app($command)->handle($site, $viewer, $payload);
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $site = app(SiteScope::class);
        $rows = [];

        foreach (Catalog::purchases($site)->get() as $purchase) {
            $grant = Catalog::grant($site, $purchase->package_id)->first();
            $active = $grant !== null && ! $grant->disabled_at && ! $grant->revoked_at;
            $status = $active ? 'enabled' : ($grant !== null ? 'disabled' : 'available');
            $key = (string) $purchase->package_id;

            $rows[$key] = [
                'package' => $key,
                'purchase' => (string) $purchase->grant_id,
                'version' => (string) $purchase->version,
                'versionRaw' => $purchase->version,
                'expected' => (int) ($grant->version ?? 0),
                'digest' => $active ? (string) $grant->digest : (string) $purchase->digest,
                'status' => $status,
            ];
        }

        return $rows;
    }
}
