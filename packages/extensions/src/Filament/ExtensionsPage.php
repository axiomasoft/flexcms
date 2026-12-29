<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use CoreX\Context\ExecutionContext;
use CoreX\Panels\Enums\AdminNavGroup;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Extensions\Catalog;
use FlexCMS\Extensions\Contracts\DisablePackageAction;
use FlexCMS\Extensions\Contracts\PublicationHeadReader;
use FlexCMS\Extensions\DisablePackage;
use FlexCMS\Extensions\Internal\ExtensionScope;
use FlexCMS\Extensions\RequestInstall;
use FlexCMS\System\Contracts\InstallationMarkerReader;
use Illuminate\Support\Str;
use UnitEnum;

final class ExtensionsPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'extensions-manage';

    protected static ?string $azguardKey = 'extensions-manage';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 10;

    protected string $view = 'extensions::filament.extensions-page';

    public static function getNavigationGroup(): UnitEnum
    {
        return AdminNavGroup::System;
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
        $scope = $this->resolveScope();
        if ($scope === null) {
            return;
        }
        $ext = ExtensionScope::from($scope);
        $actor = auth()->guard()->user();
        $purchase = $record['purchase'] ?? '';
        $package = $record['package'] ?? '';
        $expected = $record['expected'] ?? 0;
        $digest = $record['digest'] ?? '';
        $release = app()->bound(InstallationMarkerReader::class)
            ? app(InstallationMarkerReader::class)->activeRelease($ext->installationId)
            : 'b1';

        $generation = null;
        if ($action === 'disable' && app()->bound(PublicationHeadReader::class)) {
            $reader = app(PublicationHeadReader::class);
            if (method_exists($reader, 'currentGeneration')) {
                $generation = $reader->currentGeneration($scope);
            }
        }

        $payload = [
            'action' => $action,
            'identity' => $actor?->getAuthIdentifier(),
            'purchase' => is_string($purchase) ? $purchase : '',
            'package' => is_string($package) ? $package : '',
            'version' => $record['versionRaw'] ?? '',
            'expected' => is_int($expected) ? $expected : 0,
            'digest' => is_string($digest) ? $digest : '',
            'release' => $release ?? 'b1',
            'generation' => $generation,
            'operation' => (string) Str::uuid(),
        ];

        if ($action === 'install') {
            app(RequestInstall::class)->handle($ext, is_object($actor) ? $actor : null, $payload);

            return;
        }

        $disabler = app()->bound(DisablePackageAction::class)
            ? app(DisablePackageAction::class)
            : app(DisablePackage::class);
        $disabler->handle($ext, is_object($actor) ? $actor : null, $payload);
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $scope = $this->resolveScope();
        if ($scope === null) {
            return [];
        }
        $ext = ExtensionScope::from($scope);
        $rows = [];

        foreach (Catalog::purchases($ext)->get() as $purchase) {
            $packageId = is_string($purchase->package_id ?? null) ? $purchase->package_id : '';
            $grant = Catalog::grant($ext, $packageId)->first();
            $enabled = $grant !== null && ($grant->enabled ?? false) === true && ($grant->revoked_at ?? null) === null;
            $status = $enabled ? 'enabled' : ($grant !== null ? 'disabled' : 'available');
            $entitlementId = is_string($purchase->entitlement_id ?? null) ? $purchase->entitlement_id : '';
            $version = is_string($purchase->version ?? null) ? $purchase->version : '';
            $expected = $grant !== null && is_int($grant->grant_version ?? null) ? $grant->grant_version : 0;
            $grantDigest = $grant !== null && is_string($grant->digest ?? null) ? $grant->digest : '';
            $purchaseDigest = is_string($purchase->receipt_digest ?? null) ? $purchase->receipt_digest : '';

            $rows[$packageId] = [
                'package' => $packageId,
                'purchase' => $entitlementId,
                'version' => $version,
                'versionRaw' => $version,
                'expected' => $expected,
                'digest' => $enabled ? $grantDigest : $purchaseDigest,
                'status' => $status,
            ];
        }

        return $rows;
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
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
