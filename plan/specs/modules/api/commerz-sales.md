# axiomasoft/commerz-sales · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/sales/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Carts

### Carts

`Carts/Contracts/Carts.php:48` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Carts\Contracts\Carts
  create(CreateCart $command): CartView  // L53
  addLine(AddCartLine $command): CartView  // L62
  setLineQuantity(SetCartLineQuantity $command): CartView  // L68
  removeLine(RemoveCartLine $command): CartView  // L71
  enterCode(EnterCode $command): CartView  // L74
  removeCode(RemoveCode $command): CartView  // L77
  setCustomer(SetCartCustomer $command): CartView  // L80
  setAddress(SetCartAddress $command): CartView  // L83
  setPickupPoint(SetCartPickupPoint $command): CartView  // L86
  selectDelivery(SelectDelivery $command): CartView  // L89
  clearDelivery(ClearDelivery $command): CartView  // L92
  selectGroupDelivery(SelectGroupDelivery $command): CartView  // L99
  clearGroupDelivery(ClearGroupDelivery $command): CartView  // L102
  find(CartId $id): CartView  // L105
  list(ListCarts $query): Page  // L108
  quote(CartId $id): QuoteResult  // L119
  quoteSplitDelivery(CartId $id): SplitDeliveryQuote  // L129
  deliveryOptions(CartId $id): array  // L141
  groupDeliveryOptions(CartId $id, array $lineIds, ?Address $destination = null, ?PickupPointDestination $pickupPoint = null): array  // L154
```

## Checkout

### Checkout

`Checkout/Contracts/Checkout.php:34` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Checkout\Contracts\Checkout
  place(PlaceOrder $command): OrderView  // L57
  placeGroup(PlaceOrder $command): PlacedOrderGroup  // L60
```

### OrderSplitterPort

`Checkout/Contracts/OrderSplitterPort.php:16` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Checkout\Contracts\OrderSplitterPort
  split(QuoteResult $quote): array  // L23
```

## Exchanges

### Exchanges

`Exchanges/Contracts/Exchanges.php:40` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Exchanges\Contracts\Exchanges
  createExchange(CreateOrderExchange $command): OrderExchange  // L46
  completeExchange(CompleteOrderExchange $command): OrderExchange  // L51
  cancelExchange(CancelOrderExchange $command): OrderExchange  // L56
  findExchange(ExchangeId $id): OrderExchange  // L61
  listExchanges(ListOrderExchanges $query): Page  // L66
  createClaim(CreateOrderClaim $command): OrderClaim  // L72
  fulfillClaim(FulfillOrderClaim $command): OrderClaim  // L77
  cancelClaim(CancelOrderClaim $command): OrderClaim  // L82
  findClaim(ClaimId $id): OrderClaim  // L87
  listClaims(ListOrderClaims $query): Page  // L92
```

## Fulfillments

### FulfillmentOrders

`Fulfillments/Contracts/FulfillmentOrders.php:28` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Fulfillments\Contracts\FulfillmentOrders
  create(CreateFulfillmentOrder $command): FulfillmentOrder  // L40
  reassign(ReassignFulfillmentOrder $command): FulfillmentOrder  // L48
  transition(TransitionFulfillmentOrder $command): FulfillmentOrder  // L56
  find(FulfillmentOrderId $id): FulfillmentOrder  // L59
  list(ListFulfillmentOrders $query): Page  // L62
  forOrder(OrderId $order): array  // L65
```

### Fulfillments

`Fulfillments/Contracts/Fulfillments.php:34` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Fulfillments\Contracts\Fulfillments
  create(CreateFulfillment $command): FulfillmentView  // L47
  ship(ShipFulfillment $command): FulfillmentView  // L55
  book(BookFulfillment $command): FulfillmentView  // L71
  markDelivered(MarkFulfillmentDelivered $command): FulfillmentView  // L77
  find(FulfillmentId $id): FulfillmentView  // L80
  list(ListFulfillments $query): Page  // L83
```

## Gateways

### AcquiringPaymentGateway

`Gateways/Contracts/AcquiringPaymentGateway.php:25` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Gateways\Contracts\AcquiringPaymentGateway extends CapablePaymentGateway
  authorize(GatewayAuthorizeRequest $request): GatewayPaymentResult  // L32
  capture(GatewayCaptureRequest $request): GatewayCaptureResult  // L39
  void(GatewayVoidRequest $request): GatewayPaymentResult  // L46
  incrementalAuthorize(GatewayIncrementalAuthRequest $request): GatewayPaymentResult  // L53
```

### CapablePaymentGateway

`Gateways/Contracts/CapablePaymentGateway.php:15` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Gateways\Contracts\CapablePaymentGateway extends PaymentGateway
  capabilities(): PaymentCapabilities  // L17
```

### PaymentGateway

`Gateways/Contracts/PaymentGateway.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Gateways\Contracts\PaymentGateway
  key(): string  // L22
  initiate(GatewayPaymentRequest $request): GatewayPaymentResult  // L31
  find(string $reference): ?GatewayPaymentResult  // L38
  refund(GatewayRefundRequest $request): GatewayRefundResult  // L45
  findRefund(string $reference): ?GatewayRefundResult  // L47
```

## Laravel

### SalesRegistrar

`Laravel/Registrars/SalesRegistrar.php:55` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Laravel\Registrars\SalesRegistrar implements PackageRegistrar
  register(Application $app): void  // L58
  boot(Application $app): void  // L88
```

## Numbering

### OrderNumberGenerator

`Numbering/Contracts/OrderNumberGenerator.php:13` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Numbering\Contracts\OrderNumberGenerator
  key(): string  // L18
  next(OrderNumbering $numbering): string  // L24
```

## OrderChanges

### OrderChangeCompensator

`OrderChanges/Contracts/OrderChangeCompensator.php:24` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\OrderChanges\Contracts\OrderChangeCompensator
  compensateIncrease(OrderChangeId $changeId, OrderView $order, Money $delta, CompensationPreference $preference, ?IdempotencyKey $idempotencyKey = null, ?ActorRef $actor = null): CompensationOutcome  // L30
  compensateDecrease(OrderChangeId $changeId, OrderView $order, Money $overpaid, CompensationPreference $preference, ?IdempotencyKey $idempotencyKey = null, ?ActorRef $actor = null): CompensationOutcome  // L44
```

### OrderChanges

`OrderChanges/Contracts/OrderChanges.php:39` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\OrderChanges\Contracts\OrderChanges
  create(CreateOrderChange $command): OrderChangeView  // L47
  addAction(AddOrderChangeAction $command): OrderChangeView  // L57
  preview(OrderChangeId $change): OrderChangePreview  // L73
  confirm(OrderChangeId $change, int $expectedOrderVersion, ?CompensationPreference $compensation = null, ?IdempotencyKey $idempotencyKey = null, ?ActorRef $actor = null): OrderChangeConfirmation  // L96
  cancel(CancelOrderChange $command): OrderChangeView  // L110
  find(OrderChangeId $id): OrderChangeView  // L113
  listForOrder(OrderId $order): array  // L116
```

## Orders

### Orders

`Orders/Contracts/Orders.php:35` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Orders\Contracts\Orders
  draft(DraftOrder $command): CartView  // L47
  find(OrderId $id): OrderView  // L50
  findByNumber(StoreId $store, string $number): OrderView  // L53
  list(ListOrders $query): Page  // L56
  history(OrderId $id): array  // L65
  cancel(CancelOrder $command): OrderView  // L75
  cancelLines(CancelOrderLines $command): OrderView  // L86
  expireDue(ExpireOrders $command): ExpireReport  // L92
  erasePersonalData(CustomerRef $customer): int  // L101
```

## Panels

### FulfillmentsPanel

`Panels/FulfillmentsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Panels\FulfillmentsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### OrdersPanel

`Panels/OrdersPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Panels\OrdersPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### PaymentsPanel

`Panels/PaymentsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Panels\PaymentsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### ReturnsPanel

`Panels/ReturnsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Panels\ReturnsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

## Payments

### PaymentCollections

`Payments/Contracts/PaymentCollections.php:48` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Payments\Contracts\PaymentCollections
  create(CreatePaymentCollection $command): PaymentCollectionView  // L58
  find(PaymentCollectionId $id): PaymentCollectionView  // L61
  forOrder(OrderId $order): array  // L64
  forTarget(string $targetRef): array  // L67
  addStoredValueSession(AddStoredValueSession $command): PaymentCollectionView  // L81
  authorizeGatewaySession(AuthorizeGatewaySession $command): PaymentCollectionView  // L98
  captureSession(CapturePaymentSession $command): PaymentCollectionView  // L121
  incrementalAuthorize(IncrementalAuthorizeSession $command): PaymentCollectionView  // L137
  voidSession(VoidPaymentSession $command): PaymentCollectionView  // L154
  cancel(CancelPaymentCollection $command): PaymentCollectionView  // L170
```

### PaymentCustomization

`Payments/Contracts/PaymentCustomization.php:19` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Sales\Payments\Contracts\PaymentCustomization
  key(): string  // L24
  priority(): int  // L27
  customize(PaymentCustomizationContext $context): array  // L34
```

### PaymentMethodResolver

`Payments/Contracts/PaymentMethodResolver.php:13` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Payments\Contracts\PaymentMethodResolver
  resolve(PaymentCustomizationContext $context, array $customizers = []): array  // L22
```

### Payments

`Payments/Contracts/Payments.php:37` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Payments\Contracts\Payments
  initiate(InitiatePayment $command): PaymentView  // L54
  recordEvent(RecordPaymentEvent $command): PaymentEventResult  // L65
  reconcile(ReconcilePayment $command): PaymentView  // L78
  find(PaymentId $id): PaymentView  // L81
  list(ListPayments $query): Page  // L84
```

## Refunds

### Refunds

`Refunds/Contracts/Refunds.php:38` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Refunds\Contracts\Refunds
  issue(IssueRefund $command): RefundView  // L58
  recordEvent(RecordRefundEvent $command): RefundEventResult  // L69
  reconcile(ReconcileRefund $command): RefundView  // L82
  find(RefundId $id): RefundView  // L85
  list(ListRefunds $query): Page  // L88
```

## Returns

### Returns

`Returns/Contracts/Returns.php:28` · `проверить атрибуты в исходнике`

```php
interface Commerz\Sales\Returns\Contracts\Returns
  request(RequestReturn $command): ReturnView  // L39
  receive(ReceiveReturn $command): ReturnView  // L50
  cancel(CancelReturn $command): ReturnView  // L58
  find(ReturnId $id): ReturnView  // L61
  list(ListReturns $query): Page  // L64
```

## Schema

### SalesSchemaSets

`Schema/SalesSchemaSets.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Sales\Schema\SalesSchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L21
  sets(): array  // L27
```
