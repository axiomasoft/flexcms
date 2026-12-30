<?php

declare(strict_types=1);

namespace FlexStore\Core\Filament;

use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\OrderId;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use FlexCMS\Panels\Concerns\GatesNavigationByFeature;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexStore\Core\Filament\Resources\Orders\ListOrders;
use FlexStore\Core\Models\OrderRecord;

final class OrderResource extends Resource
{
    use AuthorizesResource;
    use GatesNavigationByFeature;

    protected static ?string $model = OrderRecord::class;

    protected static ?string $slug = 'orders';

    protected static ?string $azguardKey = 'store-orders';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 20;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_STORE;
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.commerce.orders');
    }

    public static function getModelLabel(): string
    {
        return self::trans('admin.commerce.orders');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(self::trans('admin.commerce.columns.order_number'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('total_minor')
                    ->label(self::trans('admin.commerce.columns.total'))
                    ->formatStateUsing(static fn (mixed $state, OrderRecord $record): string => self::formatAcceptedTotal($record)),
                TextColumn::make('pickup')
                    ->label(self::trans('admin.commerce.shipping'))
                    ->state(static fn (OrderRecord $record): string => self::formatAcceptedPickup($record)),
                TextColumn::make('state')
                    ->label(self::trans('admin.commerce.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        'paid', 'fulfilled' => 'success',
                        'cancelled', 'refunded' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('payment_state')
                    ->label('Payment')
                    ->badge(),
                TextColumn::make('fulfillment_state')
                    ->label('Fulfillment')
                    ->badge(),
            ])
            ->emptyStateHeading(self::trans('admin.commerce.orders'));
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
        ];
    }

    /**
     * Formats order total from TermsV1 `totals.{totalMinor,currency}`.
     *
     * @param  array<string, mixed>  $terms
     */
    public static function formatTermsTotal(array $terms): string
    {
        $totals = $terms['totals'] ?? null;
        if (is_array($totals)) {
            $minor = $totals['totalMinor'] ?? null;
            $currency = $totals['currency'] ?? null;
            if ((is_int($minor) || is_string($minor)) && is_string($currency) && $currency !== '') {
                return number_format(((int) $minor) / 100, 2, '.', ' ').' '.$currency;
            }
        }

        return '—';
    }

    /**
     * Formats pickup location from TermsV1 `delivery.pickupPoint.{name,address}`.
     *
     * @param  array<string, mixed>  $terms
     */
    public static function formatTermsPickup(array $terms): string
    {
        $delivery = $terms['delivery'] ?? null;
        if (! is_array($delivery)) {
            return '—';
        }
        $point = $delivery['pickupPoint'] ?? null;
        if (is_array($point)) {
            $name = is_string($point['name'] ?? null) ? $point['name'] : '';
            $address = is_string($point['address'] ?? null) ? $point['address'] : '';
            $joined = trim($name.($name !== '' && $address !== '' ? ' · ' : '').$address);
            if ($joined !== '') {
                return $joined;
            }
        }
        $code = is_string($delivery['methodCode'] ?? null) ? $delivery['methodCode'] : '';

        return $code !== '' ? $code : '—';
    }

    /** @var ?\WeakMap<OrderRecord, array<string, mixed>|false> */
    private static ?\WeakMap $acceptedTermsCache = null;

    /** @return ?array<string, mixed> */
    private static function acceptedTermsFor(OrderRecord $record): ?array
    {
        self::$acceptedTermsCache ??= new \WeakMap;
        if (isset(self::$acceptedTermsCache[$record])) {
            $cached = self::$acceptedTermsCache[$record];

            return is_array($cached) ? $cached : null;
        }

        $accepted = Sales::confirmedCheckout()->acceptedForOrder(new OrderId($record->id));
        if ($accepted === null) {
            self::$acceptedTermsCache[$record] = false;

            return null;
        }

        self::$acceptedTermsCache[$record] = $accepted->terms;

        return $accepted->terms;
    }

    private static function formatAcceptedTotal(OrderRecord $record): string
    {
        $terms = self::acceptedTermsFor($record);

        return $terms !== null ? self::formatTermsTotal($terms) : '—';
    }

    private static function formatAcceptedPickup(OrderRecord $record): string
    {
        $terms = self::acceptedTermsFor($record);

        return $terms !== null ? self::formatTermsPickup($terms) : '—';
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
