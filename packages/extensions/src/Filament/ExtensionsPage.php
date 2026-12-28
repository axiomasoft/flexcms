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
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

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

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.extensions');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.extensions.navigation');
    }

    public function getTitle(): string
    {
        return self::trans('admin.extensions.plural_label');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('package')
                    ->label(self::trans('admin.extensions.columns.package'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('version')
                    ->label(self::trans('admin.extensions.columns.version'))
                    ->badge(),
                TextColumn::make('status')
                    ->label(self::trans('admin.extensions.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        'enabled' => 'success',
                        'disabled' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(static fn (string $state): string => self::trans('admin.extensions.statuses.'.$state)),
            ])
            ->recordActions([
                Action::make('install')
                    ->label(self::trans('admin.extensions.actions.install'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') !== 'enabled')
                    ->action(function (array $record): void {
                        /** @var array<string, mixed> $record */
                        $this->dispatchPackageAction('install', $record);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.extensions.messages.installed'))
                            ->send();
                    }),
                Action::make('disable')
                    ->label(self::trans('admin.extensions.actions.disable'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => ($record['status'] ?? '') === 'enabled')
                    ->action(function (array $record): void {
                        /** @var array<string, mixed> $record */
                        $this->dispatchPackageAction('disable', $record);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.extensions.messages.disabled'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.extensions.plural_label'));
    }

    /** @param array<string, mixed> $record */
    private function dispatchPackageAction(string $action, array $record): void
    {
        $site = app(SiteScope::class);
        $viewer = app(Viewer::class);
        $purchase = $record['purchase'] ?? '';
        $package = $record['package'] ?? '';
        $expected = $record['expected'] ?? 0;
        $digest = $record['digest'] ?? '';
        $payload = [
            'action' => $action,
            'identity' => auth()->guard()->user()?->getAuthIdentifier(),
            'purchase' => is_string($purchase) ? $purchase : '',
            'package' => is_string($package) ? $package : '',
            'version' => $record['versionRaw'] ?? '',
            'expected' => is_int($expected) ? $expected : 0,
            'digest' => is_string($digest) ? $digest : '',
            'release' => app(InstallationMarkerReader::class)->activeRelease($site->installationId),
            'generation' => $action === 'disable' && app()->bound(PublicationHeadReader::class)
                ? app(PublicationHeadReader::class)->currentGeneration($site)
                : null,
            'operation' => (string) Str::uuid(),
        ];

        if ($action === 'install') {
            app(RequestInstall::class)->handle($site, $viewer, $payload);

            return;
        }
        app(DisablePackageAction::class)->handle($site, $viewer, $payload);
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $site = app(SiteScope::class);
        $rows = [];

        foreach (Catalog::purchases($site)->get() as $purchase) {
            $packageId = is_string($purchase->package_id ?? null) ? $purchase->package_id : '';
            $grant = Catalog::grant($site, $packageId)->first();
            $disabledAt = $grant !== null ? ($grant->disabled_at ?? null) : null;
            $revokedAt = $grant !== null ? ($grant->revoked_at ?? null) : null;
            $active = $grant !== null && $disabledAt === null && $revokedAt === null;
            $status = $active ? 'enabled' : ($grant !== null ? 'disabled' : 'available');
            $grantId = is_string($purchase->grant_id ?? null) ? $purchase->grant_id : '';
            $version = is_string($purchase->version ?? null) ? $purchase->version : '';
            $expected = $grant !== null && is_int($grant->version ?? null) ? $grant->version : 0;
            $grantDigest = $grant !== null && is_string($grant->digest ?? null) ? $grant->digest : '';
            $purchaseDigest = is_string($purchase->digest ?? null) ? $purchase->digest : '';

            $rows[$packageId] = [
                'package' => $packageId,
                'purchase' => $grantId,
                'version' => $version,
                'versionRaw' => $purchase->version ?? '',
                'expected' => $expected,
                'digest' => $active ? $grantDigest : $purchaseDigest,
                'status' => $status,
            ];
        }

        return $rows;
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
