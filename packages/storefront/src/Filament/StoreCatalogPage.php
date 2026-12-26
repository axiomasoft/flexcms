<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament;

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
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Commerz\ManageCatalog;
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class StoreCatalogPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'catalog';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?int $navigationSort = 10;

    protected string $view = 'storefront::filament.catalog-page';

    public static function siteRight(): string
    {
        return 'catalog';
    }

    public static function getNavigationGroup(): string
    {
        return self::trans('admin.nav.commerce');
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.commerce.catalog');
    }

    public function getTitle(): string
    {
        return self::trans('admin.commerce.products');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(self::trans('admin.commerce.actions.create_product'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(self::trans('admin.commerce.actions.create_product'))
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
                    app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

                    Notification::make()
                        ->success()
                        ->title(self::trans('admin.commerce.messages.product_saved'))
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('alias')
                    ->label('Alias')
                    ->searchable()
                    ->badge(),
                TextColumn::make('sku')
                    ->label(self::trans('admin.commerce.columns.sku'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('name')
                    ->label(self::trans('admin.commerce.columns.name'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('price')
                    ->label(self::trans('admin.commerce.columns.price')),
                TextColumn::make('stock')
                    ->label(self::trans('admin.commerce.columns.stock')),
                TextColumn::make('status')
                    ->label(self::trans('admin.commerce.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'in_stock' ? 'success' : 'gray')
                    ->formatStateUsing(static fn (string $state): string => self::trans('admin.commerce.statuses.'.$state)),
            ])
            ->recordActions([
                Action::make('update_stock_price')
                    ->label(self::trans('admin.commerce.actions.adjust_stock'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema([
                        TextInput::make('price')
                            ->label(self::trans('admin.commerce.columns.price'))
                            ->numeric()
                            ->required()
                            ->default(static fn (array $record): int => self::int($record['priceMinor'] ?? null)),
                        TextInput::make('stock')
                            ->label(self::trans('admin.commerce.columns.stock'))
                            ->numeric()
                            ->required()
                            ->default(0),
                    ])
                    ->action(function (array $record, array $data): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'save',
                            'alias' => self::str($record['alias'] ?? null),
                            'price' => self::str($data['price'] ?? null),
                            'stock' => self::str($data['stock'] ?? '0'),
                        ];
                        app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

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
                    ->visible(static fn (array $record): bool => (bool) ($record['active'] ?? false))
                    ->action(function (array $record): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'withdraw',
                            'alias' => self::str($record['alias'] ?? null),
                        ];
                        app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(self::trans('admin.commerce.messages.product_saved'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(self::trans('admin.commerce.products'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(ManageCatalog::class)->rows(app(SiteScope::class)) as $item) {
            $alias = $item['alias'];
            $available = $item['available'];
            $rows[$alias] = [
                'alias' => $alias,
                'sku' => $item['sku'],
                'name' => $item['name'],
                'priceMinor' => $item['price'],
                'price' => number_format($item['price'] / 100, 2, '.', ' '),
                'stock' => $available.' / '.$item['onHand'],
                'active' => $item['active'],
                'status' => $item['active'] && $available > 0 ? 'in_stock' : 'out_of_stock',
            ];
        }

        return $rows;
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

    private static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) || is_float($value) ? (int) $value : 0;
    }
}
