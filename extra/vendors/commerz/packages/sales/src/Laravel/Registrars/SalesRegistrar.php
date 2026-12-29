<?php

declare(strict_types=1);

namespace Commerz\Sales\Laravel\Registrars;

use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Delivery\Contracts\CheckedPickup;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Contracts\ConditionalCartChanges;
use Commerz\Sales\Carts\Internal\DatabaseCarts;
use Commerz\Sales\Carts\Internal\LockedCartChanges;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;
use Commerz\Sales\Checkout\Internal\CheckoutOffers;
use Commerz\Sales\Checkout\Internal\ConfirmedOrderPlacement;
use Commerz\Sales\Checkout\Internal\MultiOrderPlacementCoordinator;
use Commerz\Sales\Checkout\Internal\OrderPlacement;
use Commerz\Sales\Checkout\Internal\SingleOrderSplitter;
use Commerz\Sales\Common\Internal\CartLines;
use Commerz\Sales\Common\Internal\CartQuoter;
use Commerz\Sales\Common\Internal\CartRows;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Diagnostics\SalesDoctorCheck;
use Commerz\Sales\Exchanges\Contracts\Exchanges;
use Commerz\Sales\Exchanges\Internal\DatabaseExchanges;
use Commerz\Sales\Fulfillments\Contracts\FulfillmentOrders;
use Commerz\Sales\Fulfillments\Contracts\Fulfillments;
use Commerz\Sales\Fulfillments\Internal\DatabaseFulfillmentOrders;
use Commerz\Sales\Fulfillments\Internal\DatabaseFulfillments;
use Commerz\Sales\Internal\Console\ExpireOrdersCommand;
use Commerz\Sales\OrderChanges\Contracts\OrderChangeCompensator;
use Commerz\Sales\OrderChanges\Contracts\OrderChanges;
use Commerz\Sales\OrderChanges\Internal\DatabaseOrderChanges;
use Commerz\Sales\OrderChanges\Internal\DefaultOrderChangeCompensator;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Internal\DatabaseOrders;
use Commerz\Sales\Payments\Contracts\PaymentCollections;
use Commerz\Sales\Payments\Contracts\PaymentMethodResolver;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Internal\ContributedPaymentMethodResolver;
use Commerz\Sales\Payments\Internal\DatabasePaymentCollections;
use Commerz\Sales\Payments\Internal\DatabasePayments;
use Commerz\Sales\Plugins\SalesPlugin;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Internal\DatabaseRefunds;
use Commerz\Sales\Returns\Contracts\Returns;
use Commerz\Sales\Returns\Internal\DatabaseReturns;
use Commerz\Sales\Sales;
use Commerz\Schema\CommerzSchemaSets;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Commerz\Time\Contracts\Clock;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Contributions\Contributions;

/**
 * Wires Commerz sales services, extension plugin, options, schema ownership, diagnostics, and panels.
 */
#[Spi(kind: SpiKind::Call, since: '0.1')]
final class SalesRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(SalesPlugin::class);

        $app->singleton(SalesDoctorCheck::class, static fn (Application $app): SalesDoctorCheck => new SalesDoctorCheck(
            config: $app->make(ConfigRepository::class),
            optionsResolver: static fn (): SalesOptions => $app->make(SalesOptions::class),
            contributionsResolver: static fn (): Contributions => $app->make(Contributions::class),
        ));

        CommerzSchemaSets::governMigrations($app);

        $app->singleton(Carts::class, DatabaseCarts::class);
        $app->singleton(ConditionalCartChanges::class, static fn (Application $app): LockedCartChanges => new LockedCartChanges(
            transactions: $app->make(Transactions::class),
            rows: $app->make(CartRows::class),
            lines: $app->make(CartLines::class),
            quoter: $app->make(CartQuoter::class),
            clock: $app->make(Clock::class),
            checkedPickup: $app->bound(CheckedPickup::class) ? $app->make(CheckedPickup::class) : null,
        ));
        $app->singletonIf(OrderSplitterPort::class, SingleOrderSplitter::class);
        $app->singleton(Checkout::class, OrderPlacement::class);
        $app->singleton(ConfirmedCheckout::class, static fn (Application $app): ConfirmedOrderPlacement => new ConfirmedOrderPlacement(
            transactions: $app->make(Transactions::class),
            termsGuard: $app->make(SaleTermsGuard::class),
            receipts: $app->make(OperationReceipts::class),
            contributions: $app->make(Contributions::class),
            channels: $app->make(Channels::class),
            stores: $app->make(Stores::class),
            customers: $app->make(CustomerDirectory::class),
            carts: $app->make(CartRows::class),
            quoter: $app->make(CartQuoter::class),
            config: $app->make(SalesOptions::class),
            coordinator: $app->make(MultiOrderPlacementCoordinator::class),
            offers: $app->make(CheckoutOffers::class),
            clock: $app->make(Clock::class),
            checkedPickup: $app->bound(CheckedPickup::class) ? $app->make(CheckedPickup::class) : null,
        ));
        $app->singleton(Orders::class, DatabaseOrders::class);
        $app->singletonIf(OrderChangeCompensator::class, DefaultOrderChangeCompensator::class);
        $app->singleton(OrderChanges::class, DatabaseOrderChanges::class);
        $app->singleton(Payments::class, DatabasePayments::class);
        $app->singleton(PaymentCollections::class, DatabasePaymentCollections::class);
        $app->singleton(PaymentMethodResolver::class, ContributedPaymentMethodResolver::class);
        $app->singleton(Fulfillments::class, DatabaseFulfillments::class);
        $app->singleton(FulfillmentOrders::class, DatabaseFulfillmentOrders::class);
        $app->singleton(Returns::class, DatabaseReturns::class);
        $app->singleton(Refunds::class, DatabaseRefunds::class);
        $app->singleton(Exchanges::class, DatabaseExchanges::class);
        $app->singleton(Sales::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([
                    ExpireOrdersCommand::class,
                ]);
            });
        }
    }
}
