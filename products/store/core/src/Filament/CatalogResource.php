<?php

declare(strict_types=1);

namespace FlexStore\Core\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Concerns\GatesNavigationByFeature;
use FlexCMS\Panels\Concerns\ScopesToActiveScope;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexStore\Core\Commerz\ManageCatalog;
use FlexStore\Core\Filament\Resources\Catalog\ListCatalogLinks;
use FlexStore\Core\Models\CatalogLink;
use Illuminate\Support\Str;

final class CatalogResource extends Resource
{
    use AuthorizesResource, GatesNavigationByFeature, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static ?string $model = CatalogLink::class;

    protected static ?string $slug = 'catalog';

    protected static ?string $azguardKey = 'store-catalog';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_STORE;
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.commerce.catalog');
    }

    public static function getModelLabel(): string
    {
        return self::trans('admin.commerce.products');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('alias')
                    ->label('Alias')
                    ->searchable()
                    ->badge(),
                TextColumn::make('sellable')
                    ->label('Sellable')
                    ->copyable(),
                TextColumn::make('item_id')
                    ->label('Stock Item')
                    ->copyable(),
            ])
            ->headerActions([
                Action::make('create_product')
                    ->label(self::trans('admin.commerce.actions.create_product'))
                    ->icon(Heroicon::OutlinedPlus)
                    ->schema([
                        TextInput::make('name')->label(self::trans('admin.commerce.columns.name'))->required()->maxLength(120),
                        TextInput::make('handle')->label('Handle')->required()->maxLength(48),
                        TextInput::make('sku_a')->label('SKU A')->required()->maxLength(64),
                        TextInput::make('price_a')->label('Price A (minor)')->numeric()->required(),
                        TextInput::make('stock_a')->label('Stock A')->numeric()->required()->default(0),
                        TextInput::make('sku_b')->label('SKU B')->required()->maxLength(64),
                        TextInput::make('price_b')->label('Price B (minor)')->numeric()->required(),
                        TextInput::make('stock_b')->label('Stock B')->numeric()->required()->default(0),
                    ])
                    ->action(function (array $data): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'create',
                            'name' => self::str($data['name'] ?? null),
                            'handle' => self::str($data['handle'] ?? null),
                            'sku_a' => self::str($data['sku_a'] ?? null),
                            'price_a' => self::str($data['price_a'] ?? null),
                            'stock_a' => self::str($data['stock_a'] ?? '0'),
                            'sku_b' => self::str($data['sku_b'] ?? null),
                            'price_b' => self::str($data['price_b'] ?? null),
                            'stock_b' => self::str($data['stock_b'] ?? '0'),
                        ];
                        app(ManageCatalog::class)->submit(app(ExecutionContext::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.commerce.messages.product_saved'))
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('update_stock_price')
                    ->label(self::trans('admin.commerce.actions.adjust_stock'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema([
                        TextInput::make('price')
                            ->label(self::trans('admin.commerce.columns.price'))
                            ->numeric()
                            ->required(),
                        TextInput::make('stock')
                            ->label(self::trans('admin.commerce.columns.stock'))
                            ->numeric()
                            ->required()
                            ->default(0),
                    ])
                    ->action(function (CatalogLink $record, array $data): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'save',
                            'alias' => $record->alias,
                            'price' => self::str($data['price'] ?? null),
                            'stock' => self::str($data['stock'] ?? '0'),
                        ];
                        app(ManageCatalog::class)->submit(app(ExecutionContext::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.commerce.messages.stock_updated'))
                            ->send();
                    }),
                Action::make('withdraw')
                    ->label(self::trans('admin.pages.actions.unpublish'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (CatalogLink $record): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'withdraw',
                            'alias' => $record->alias,
                        ];
                        app(ManageCatalog::class)->submit(app(ExecutionContext::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.commerce.messages.product_saved'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.commerce.products'));
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListCatalogLinks::route('/'),
        ];
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
