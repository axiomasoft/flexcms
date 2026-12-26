<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament;

use BackedEnum;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\AcceptedOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\Orders\Data\ListOrders;
use Commerz\Sales\Orders\Data\OrderView;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Commerz\StoreBinding;
use Illuminate\Contracts\Support\Htmlable;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use UnitEnum;

final class StoreOrdersPage extends Page implements HasTable, RequiresSiteRight
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $slug = 'orders';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 20;

    protected string $view = 'storefront::filament.orders-page';

    public static function siteRight(): string
    {
        return 'orders';
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('admin.nav.commerce');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.commerce.orders');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.commerce.orders');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->loadRecords())
            ->columns([
                TextColumn::make('id')
                    ->label(__('admin.commerce.columns.order_number'))
                    ->copyable()
                    ->searchable(),
                TextColumn::make('total')
                    ->label(__('admin.commerce.columns.total')),
                TextColumn::make('pickup')
                    ->label(__('admin.commerce.shipping')),
                TextColumn::make('status')
                    ->label(__('admin.commerce.columns.status'))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        'paid', 'fulfilled' => 'success',
                        'cancelled', 'refunded' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('date')
                    ->label(__('admin.commerce.columns.created_at')),
            ])
            ->recordActions([
                Action::make('view')
                    ->label(__('admin.commerce.actions.view_order'))
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(__('admin.commerce.orders'))
                    ->modalContent(static fn (array $record): Htmlable => view('storefront::filament.order-modal', [
                        'record' => $record,
                    ]))
                    ->modalSubmitAction(false),
            ])
            ->emptyStateHeading(__('admin.commerce.orders'));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadRecords(): array
    {
        $refs = app(StoreBinding::class)->resolve(app(SiteScope::class));

        /** @var array<string, OrderView> $ordersById */
        $ordersById = [];
        foreach (Sales::orders()->list(new ListOrders(channel: $refs->context()->channel))->items as $order) {
            if ($order->channel->value === $refs->channel) {
                $ordersById[$order->id->value] = $order;
            }
        }

        $acceptedByOrder = $this->loadAcceptedOffers(Sales::confirmedCheckout(), $ordersById);
        $rows = [];
        foreach ($ordersById as $orderId => $order) {
            $accepted = $acceptedByOrder[$orderId] ?? null;
            if (($accepted?->terms['testMode'] ?? null) !== true || ! $accepted->cart->equals($order->cart)) {
                continue;
            }
            $rows[$orderId] = [
                'id' => $orderId,
                'total' => (string) ($accepted->terms['total'] ?? '—'),
                'pickup' => (string) ($accepted->terms['pickup'] ?? ($accepted->terms['delivery'] ?? '—')),
                'status' => $order->state->value,
                'payment' => $order->paymentState->value,
                'fulfillment' => $order->fulfillmentState->value,
                'date' => (string) $accepted->acceptedAt,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, OrderView>  $ordersById
     * @return array<string, ?AcceptedOffer>
     */
    private function loadAcceptedOffers(ConfirmedCheckout $checkout, array $ordersById): array
    {
        if ($ordersById === []) {
            return [];
        }

        $ids = array_map(static fn (OrderView $o) => $o->id, array_values($ordersById));
        if (method_exists($checkout, 'acceptedForOrders')) {
            /** @var array<string, ?AcceptedOffer> $batched */
            $batched = $checkout->acceptedForOrders($ids);

            return $batched;
        }

        $out = [];
        foreach ($ordersById as $orderId => $order) {
            $out[$orderId] = $checkout->acceptedForOrder($order->id);
        }

        return $out;
    }
}
