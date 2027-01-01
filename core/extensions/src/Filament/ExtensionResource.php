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
use Flex\Extensions\Enums\PackageAction;
use Flex\Extensions\Filament\Resources\Extensions\ListExtensions;
use Flex\Extensions\Models\ExtensionPackage;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Registries\NavigationRegistry;

final class ExtensionResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    #[\Override]
    protected static ?string $model = ExtensionPackage::class;

    #[\Override]
    protected static ?string $slug = 'extensions';

    protected static ?string $azguardKey = 'extensions';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    #[\Override]
    protected static ?int $navigationSort = 70;

    #[\Override]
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

    public static function table(Table $table): Table
    {
        return $table
            ->records(static fn (Purchases $purchases): array => $purchases->rows())
            ->paginated(false)
            ->columns([
                TextColumn::make('package_id')->label('Package')->weight('medium'),
                TextColumn::make('version')->badge(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('publisher'),
            ])
            ->recordActions([
                self::packageAction(PackageAction::Install, 'installed'),
                self::packageAction(PackageAction::Enable, 'enabled'),
                self::packageAction(PackageAction::Disable, 'disabled'),
            ]);
    }

    private static function packageAction(PackageAction $action, string $message): Action
    {
        $disabling = $action === PackageAction::Disable;

        return Action::make($action->value)
            ->label(self::trans('admin.extensions.actions.'.$action->value))
            ->icon($disabling ? Heroicon::OutlinedXCircle : Heroicon::OutlinedCheckCircle)
            ->color($disabling ? 'danger' : 'primary')
            ->requiresConfirmation()
            ->visible(static fn (array $record): bool => ($record['action'] ?? null) === $action->value)
            ->action(static function (array $record, Purchases $purchases) use ($action, $message): void {
                $purchases->submit($action, $record['confirmation'] ?? null);

                Notification::make()
                    ->success()
                    ->title(self::trans('admin.extensions.messages.'.$message))
                    ->send();
            });
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListExtensions::route('/'),
        ];
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
