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
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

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

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.commerce');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.commerce.catalog');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.commerce.products');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label(__('admin.commerce.actions.create_product'))
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading(__('admin.commerce.actions.create_product'))
                ->schema([
                    TextInput::make('name')->label(__('admin.commerce.columns.name'))->required()->maxLength(120),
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
                        'name' => (string) ($data['name'] ?? ''),
                        'handle' => (string) ($data['handle'] ?? ''),
                        'sku_a' => (string) ($data['sku_a'] ?? ''),
                        'price_a' => (string) ($data['price_a'] ?? ''),
                        'stock_a' => (string) ($data['stock_a'] ?? '0'),
                        'sku_b' => (string) ($data['sku_b'] ?? ''),
                        'price_b' => (string) ($data['price_b'] ?? ''),
                        'stock_b' => (string) ($data['stock_b'] ?? '0'),
                    ];
                    app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

                    Notification::make()
                        ->success()
                        ->title(__('admin.commerce.messages.product_saved'))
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
                    ->label(__('admin.commerce.columns.sku'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('name')
                    ->label(__('admin.commerce.columns.name'))
                    ->searchable()
                    ->weight('medium'),
                TextColumn::make('price')
                    ->label(__('admin.commerce.columns.price')),
                TextColumn::make('stock')
                    ->label(__('admin.commerce.columns.stock')),
                TextColumn::make('status')
                    ->label(__('admin.commerce.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => $state === 'in_stock' ? 'success' : 'gray')
                    ->formatStateUsing(static fn (string $state): string => __('admin.commerce.statuses.'.$state)),
            ])
            ->recordActions([
                Action::make('update_stock_price')
                    ->label(__('admin.commerce.actions.adjust_stock'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->schema([
                        TextInput::make('price')
                            ->label(__('admin.commerce.columns.price'))
                            ->numeric()
                            ->required()
                            ->default(static fn (array $record): int => (int) ($record['priceMinor'] ?? 0)),
                        TextInput::make('stock')
                            ->label(__('admin.commerce.columns.stock'))
                            ->numeric()
                            ->required()
                            ->default(0),
                    ])
                    ->action(function (array $record, array $data): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'save',
                            'alias' => (string) ($record['alias'] ?? ''),
                            'price' => (string) ($data['price'] ?? ''),
                            'stock' => (string) ($data['stock'] ?? '0'),
                        ];
                        app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(__('admin.commerce.messages.stock_updated'))
                            ->send();
                    }),
                Action::make('withdraw')
                    ->label(__('admin.pages.actions.unpublish'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(static fn (array $record): bool => (bool) ($record['active'] ?? false))
                    ->action(function (array $record): void {
                        $payload = [
                            'key' => (string) Str::uuid(),
                            'action' => 'withdraw',
                            'alias' => (string) ($record['alias'] ?? ''),
                        ];
                        app(ManageCatalog::class)->submit(app(SiteScope::class), static fn (): array => $payload);

                        Notification::make()
                            ->success()
                            ->title(__('admin.commerce.messages.product_saved'))
                            ->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.commerce.products'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $rows = [];
        foreach (app(ManageCatalog::class)->rows(app(SiteScope::class)) as $item) {
            $alias = (string) $item['alias'];
            $available = (int) ($item['available'] ?? 0);
            $rows[$alias] = [
                'alias' => $alias,
                'sku' => (string) $item['sku'],
                'name' => (string) $item['name'],
                'priceMinor' => (int) $item['price'],
                'price' => number_format(((int) $item['price']) / 100, 2, '.', ' '),
                'stock' => $available.' / '.((int) ($item['onHand'] ?? 0)),
                'active' => (bool) ($item['active'] ?? false),
                'status' => ($item['active'] ?? false) && $available > 0 ? 'in_stock' : 'out_of_stock',
            ];
        }

        return $rows;
    }
}
