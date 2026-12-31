<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Flex\Extensions\Catalog;
use Flex\Extensions\Contracts\DisablePackageAction;
use Flex\Extensions\Contracts\PublicationHeadReader;
use Flex\Extensions\DisablePackage;
use Flex\Extensions\Filament\Resources\Extensions\ListExtensions;
use Flex\Extensions\Models\ExtensionPackage;
use Flex\Extensions\RequestInstall;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\System\Contracts\InstallationMarkerReader;
use Illuminate\Support\Str;

final class ExtensionResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static ?string $model = ExtensionPackage::class;

    protected static ?string $slug = 'extensions';

    protected static ?string $azguardKey = 'extensions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static ?int $navigationSort = 70;

    protected static bool $isGloballySearchable = false;

    /** Packages are installed once per installation and shared by its sites. */
    public static function scopeColumn(): null
    {
        return null;
    }

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_SYSTEM;
    }

    /**
     * @return array<string, array{package_id: string, version: string, kind: string, status: string, publisher: string}>
     */
    public static function rows(): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            return [];
        }

        $scope = app(ExecutionContext::class);
        if ($scope->installationId === '') {
            return [];
        }

        $rows = [];
        $query = ExtensionPackage::query()
            ->where('installation_id', $scope->installationId);
        $query->getQuery()->orderBy('package_id');
        $packages = $query->get(['package_id', 'version', 'kind', 'status', 'publisher']);

        foreach ($packages as $package) {
            $rows[$package->package_id] = [
                'package_id' => $package->package_id,
                'version' => $package->version,
                'kind' => $package->kind,
                'status' => $package->status,
                'publisher' => $package->publisher,
            ];
        }

        return $rows;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->records(static fn (): array => self::rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('package_id')->label('Package')->weight('medium'),
                TextColumn::make('version')->badge(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('publisher'),
            ])
            ->recordActions([
                Action::make('install')
                    ->label(self::trans('admin.extensions.actions.install'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(static function (array $record): bool {
                        /** @var array<string, mixed> $record */
                        $status = is_string($record['status'] ?? null) ? $record['status'] : '';

                        return $status !== 'enabled';
                    })
                    ->action(function (array $record): void {
                        /** @var array<string, mixed> $record */
                        $packageId = is_string($record['package_id'] ?? null) ? $record['package_id'] : '';
                        if ($packageId === '') {
                            return;
                        }
                        $version = is_string($record['version'] ?? null) ? $record['version'] : '';
                        self::dispatchPackageAction('install', $packageId, $version);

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
                    ->visible(static function (array $record): bool {
                        /** @var array<string, mixed> $record */
                        $status = is_string($record['status'] ?? null) ? $record['status'] : '';

                        return $status === 'enabled';
                    })
                    ->action(function (array $record): void {
                        /** @var array<string, mixed> $record */
                        $packageId = is_string($record['package_id'] ?? null) ? $record['package_id'] : '';
                        if ($packageId === '') {
                            return;
                        }
                        $version = is_string($record['version'] ?? null) ? $record['version'] : '';
                        self::dispatchPackageAction('disable', $packageId, $version);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.extensions.messages.disabled'))
                            ->send();
                    }),
            ]);
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListExtensions::route('/'),
        ];
    }

    private static function dispatchPackageAction(string $action, string $packageId, string $version): void
    {
        if (! app()->bound(ExecutionContext::class)) {
            return;
        }
        $scope = app(ExecutionContext::class);
        $actor = auth()->guard()->user();
        $principal = $actor instanceof Principal ? $actor : null;

        $grant = Catalog::grant($scope, $packageId)->first();
        $purchase = Catalog::purchases($scope)->where('package_id', $packageId)->first();
        $enabled = $grant !== null && ($grant->enabled ?? false) === true && ($grant->revoked_at ?? null) === null;
        $entitlementId = $purchase !== null && is_string($purchase->entitlement_id ?? null) ? $purchase->entitlement_id : '';
        $expected = $grant !== null && is_int($grant->grant_version ?? null) ? $grant->grant_version : 0;
        $grantDigest = $grant !== null && is_string($grant->digest ?? null) ? $grant->digest : '';
        $purchaseDigest = $purchase !== null && is_string($purchase->receipt_digest ?? null) ? $purchase->receipt_digest : '';
        $release = app()->bound(InstallationMarkerReader::class)
            ? app(InstallationMarkerReader::class)->activeRelease($scope->installationId)
            : 'b1';

        $generation = null;
        if ($action === 'disable' && app()->bound(PublicationHeadReader::class)) {
            $generation = app(PublicationHeadReader::class)->currentGeneration($scope);
        }

        $payload = [
            'action' => $action,
            'identity' => $actor?->getAuthIdentifier(),
            'purchase' => $entitlementId,
            'package' => $packageId,
            'version' => $version,
            'expected' => $expected,
            'digest' => $enabled ? $grantDigest : $purchaseDigest,
            'release' => $release ?? 'b1',
            'generation' => $generation,
            'operation' => (string) Str::uuid(),
        ];

        if ($action === 'install') {
            app(RequestInstall::class)->handle($scope, $principal, $payload);

            return;
        }

        $disabler = app()->bound(DisablePackageAction::class)
            ? app(DisablePackageAction::class)
            : app(DisablePackage::class);
        $disabler->handle($scope, $principal, $payload);
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
