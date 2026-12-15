# axiomasoft/commerz · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/core/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Пакет

### CommerzServiceProvider

`CommerzServiceProvider.php:20` · `проверить атрибуты в исходнике`

```php
class Commerz\CommerzServiceProvider extends CommerzPluginServiceProvider
  register(): void  // L33
```

## Context

### ContextResolver

`Context/Contracts/ContextResolver.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Context\Contracts\ContextResolver
  resolve(?ChannelId $channel = null): CommerceContext  // L20
```

## CustomFields

### CustomFieldIndexer

`CustomFields/Contracts/CustomFieldIndexer.php:15` · `проверить атрибуты в исходнике`

```php
interface Commerz\CustomFields\Contracts\CustomFieldIndexer
  sync(string $targetAggregate, string $aggregateId, MetadataBag $metadata, bool $creating = false): MetadataBag  // L21
  apply(string $aggregateId, PreparedCustomFields $prepared): void  // L31
  deleteAggregate(string $targetAggregate, string $aggregateId): void  // L36
  deleteField(string $targetAggregate, string $namespace, string $key): void  // L41
```

### CustomFieldQuery

`CustomFields/Contracts/CustomFieldQuery.php:16` · `проверить атрибуты в исходнике`

```php
interface Commerz\CustomFields\Contracts\CustomFieldQuery
  applyFilters(Builder $query, string $targetAggregate, string $aggregateIdColumn, array $filters, FieldVisibility $audience = FieldVisibility::PublicStorefront): Builder  // L24
  matchingIds(string $targetAggregate, array $filters, FieldVisibility $audience = FieldVisibility::PublicStorefront): array  // L38
```

### CustomFieldRegistry

`CustomFields/Contracts/CustomFieldRegistry.php:17` · `проверить атрибуты в исходнике`

```php
interface Commerz\CustomFields\Contracts\CustomFieldRegistry
  register(CustomFieldDefinition ...$definitions): void  // L19
  has(string $targetAggregate, string $namespace, string $key): bool  // L21
  get(string $targetAggregate, string $namespace, string $key): CustomFieldDefinition  // L23
  find(string $targetAggregate, string $namespace, string $key): ?CustomFieldDefinition  // L25
  forAggregate(string $targetAggregate, ?FieldVisibility $visibility = null): array  // L32
  visibleTo(string $targetAggregate, FieldVisibility $audience): array  // L40
  filterableFor(string $targetAggregate, ?FieldVisibility $audience = null): array  // L47
  all(): array  // L52
  prepareValues(string $targetAggregate, array $values, ?MetadataBag $current = null, array $remove = [], bool $creating = true, ?FieldVisibility $actorAudience = null): PreparedCustomFields  // L62
  validateMetadata(string $targetAggregate, MetadataBag $metadata, bool $creating = true): PreparedCustomFields  // L76
  projectMetadata(string $targetAggregate, MetadataBag $metadata, FieldVisibility $audience): MetadataBag  // L86
```

## Laravel

### CommerzPluginServiceProvider

`Laravel/CommerzPluginServiceProvider.php:24` · `kind: SpiKind::Implement, since: '0.1'`

```php
class Commerz\Laravel\CommerzPluginServiceProvider extends ServiceProvider
  register(): void  // L34
  boot(): void  // L63
```

### CommerzCoreRegistrar

`Laravel/Registrars/CommerzCoreRegistrar.php:66` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Laravel\Registrars\CommerzCoreRegistrar implements PackageRegistrar
  register(Application $app): void  // L69
  boot(Application $app): void  // L107
```

### CommerzPortsRegistrar

`Laravel/Registrars/CommerzPortsRegistrar.php:44` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Laravel\Registrars\CommerzPortsRegistrar implements PackageRegistrar
  register(Application $app): void  // L49
```

### CommerzStoresRegistrar

`Laravel/Registrars/CommerzStoresRegistrar.php:27` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Laravel\Registrars\CommerzStoresRegistrar implements PackageRegistrar
  register(Application $app): void  // L32
```

## Links

### CrossModuleQuery

`Links/Contracts/CrossModuleQuery.php:16` · `проверить атрибуты в исходнике`

```php
interface Commerz\Links\Contracts\CrossModuleQuery
  getLinkedForMany(string $linkCode, array $leftIds, Closure $loader): array  // L28
  getInverseLinkedForMany(string $linkCode, array $rightIds, Closure $loader): array  // L40
  whereLinked(Builder $query, string $linkCode, string $idColumn, ?string $targetId = null, bool $inverse = false): Builder  // L48
```

### LinkRegistry

`Links/Contracts/LinkRegistry.php:16` · `проверить атрибуты в исходнике`

```php
interface Commerz\Links\Contracts\LinkRegistry
  define(LinkDefinition $definition): void  // L18
  definition(string $linkCode): LinkDefinition  // L20
  hasDefinition(string $linkCode): bool  // L22
  definitions(): array  // L25
  link(string $linkCode, string $leftId, string $rightId, int $position = 0, array $extra = []): EntityLink  // L33
  unlink(string $linkCode, string $leftId, string $rightId): bool  // L42
  unlinkAllFor(string $entityType, string $entityId, ?string $linkCode = null): int  // L48
  linksForMany(string $linkCode, array $leftIds): array  // L56
  inverseLinksForMany(string $linkCode, array $rightIds): array  // L64
```

## Operations

### CommittedEvents

`Operations/Contracts/CommittedEvents.php:15` · `проверить атрибуты в исходнике`

```php
interface Commerz\Operations\Contracts\CommittedEvents
  dispatch(object $event): void  // L17
```

### OperationReceipts

`Operations/Contracts/OperationReceipts.php:20` · `проверить атрибуты в исходнике`

```php
interface Commerz\Operations\Contracts\OperationReceipts
  once(string $scope, IdempotencyKey $key, string $fingerprint, callable $work, callable $encode, callable $decode): mixed  // L34
```

### Transactions

`Operations/Contracts/Transactions.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Operations\Contracts\Transactions
  run(callable $work, int $lockTimeoutMs = 3000): mixed  // L27
  inTransaction(): bool  // L29
```

## Outbox

### Outbox

`Outbox/Contracts/Outbox.php:15` · `проверить атрибуты в исходнике`

```php
interface Commerz\Outbox\Contracts\Outbox
  record(IntegrationEvent $event): void  // L21
```

### OutboxConsumer

`Outbox/Contracts/OutboxConsumer.php:18` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Outbox\Contracts\OutboxConsumer
  key(): string  // L24
  consume(IntegrationEvent $event): void  // L26
```

## Panels

### ChannelPanel

`Panels/ChannelPanel.php:21` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Panels\ChannelPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L26
  descriptor(): PanelDescriptor  // L29
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L42
```

### PanelPermissions

`Panels/Contracts/PanelPermissions.php:14` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Panels\Contracts\PanelPermissions
  allows(PanelContext $context, PanelReference $panel, string $action): bool  // L16
```

### StorePanel

`Panels/StorePanel.php:21` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Panels\StorePanel implements PanelProvider
  __construct(private ?Container $container = null)  // L26
  descriptor(): PanelDescriptor  // L29
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L42
```

## Plugins

### DescribesConfigSchema

`Plugins/Contracts/DescribesConfigSchema.php:16` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Plugins\Contracts\DescribesConfigSchema
  configSchema(): array  // L19
```

## Ports

### AssetResolverPort

`Ports/Assets/Contracts/AssetResolverPort.php:18` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Assets\Contracts\AssetResolverPort
  resolve(AssetRef $asset, ?string $variant = null): ?ResolvedAsset  // L20
  resolveMany(array $assets, ?string $variant = null): array  // L28
  signedUrl(AssetRef $asset, DateTimeImmutable $expiresAt, ?string $variant = null): ?string  // L31
```

### CustomerDirectory

`Ports/Customers/Contracts/CustomerDirectory.php:14` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Customers\Contracts\CustomerDirectory
  find(CustomerRef $customer): ?CustomerProfile  // L17
```

### DeliveryOptions

`Ports/Delivery/Contracts/DeliveryOptions.php:13` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Delivery\Contracts\DeliveryOptions
  options(DeliveryRequest $request): array  // L16
```

### OrderRoutingRule

`Ports/Delivery/Contracts/OrderRoutingRule.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Delivery\Contracts\OrderRoutingRule
  key(): string  // L21
  apply(array $candidates, OrderRoutingContext $context): array  // L29
```

### PickupPointProvider

`Ports/Delivery/Contracts/PickupPointProvider.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Delivery\Contracts\PickupPointProvider
  key(): string  // L22
  search(PickupPointQuery $query): array  // L25
  find(string $pointId, CommerceContext $context): ?PickupPoint  // L27
```

### ShipmentBooking

`Ports/Delivery/Contracts/ShipmentBooking.php:14` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Delivery\Contracts\ShipmentBooking
  book(BookShipment $command): BookedShipment  // L17
```

### DigitalDeliveryPort

`Ports/Digital/Contracts/DigitalDeliveryPort.php:18` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Digital\Contracts\DigitalDeliveryPort
  grant(GrantDigitalDelivery $command): ?DigitalDeliveryGrant  // L21
  revoke(RevokeDigitalDelivery $command): void  // L24
  find(string $grantId): ?DigitalDeliveryGrant  // L26
```

### PriceResolver

`Ports/Prices/Contracts/PriceResolver.php:15` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Prices\Contracts\PriceResolver
  resolveMany(array $requests, CommerceContext $context): array  // L23
```

### PiiCipherPort

`Ports/Privacy/Contracts/PiiCipherPort.php:16` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Privacy\Contracts\PiiCipherPort
  encrypt(#[SensitiveParameter] string $plaintext, string $purpose = 'default'): string  // L19
  decrypt(#[SensitiveParameter] string $ciphertext, string $purpose = 'default'): string  // L22
  blindIndex(#[SensitiveParameter] string $value, string $purpose = 'default'): string  // L25
  isEncrypted(string $value): bool  // L28
```

### PromotionUsage

`Ports/Promotions/Contracts/PromotionUsage.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Promotions\Contracts\PromotionUsage
  consume(ConsumePromotionUsage $command): void  // L25
  restore(RestorePromotionUsage $command): void  // L28
```

### SellableProvider

`Ports/Sellables/Contracts/SellableProvider.php:19` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\Sellables\Contracts\SellableProvider
  key(): string  // L24
  resolve(array $refs, CommerceContext $context): array  // L32
```

### Sellables

`Ports/Sellables/Contracts/Sellables.php:19` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Sellables\Contracts\Sellables
  resolve(SellableRef $ref, CommerceContext $context): SellableSnapshot  // L25
  resolveMany(array $refs, CommerceContext $context): array  // L36
```

### StockAvailability

`Ports/Stock/Contracts/StockAvailability.php:13` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Stock\Contracts\StockAvailability
  check(CheckAvailability $query): AvailabilityAnswer  // L15
```

### StockReservations

`Ports/Stock/Contracts/StockReservations.php:21` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Stock\Contracts\StockReservations
  reserve(ReserveStock $command): ReservationResult  // L28
  release(ReleaseReservation $command): void  // L31
  consume(ConsumeReservation $command): void  // L39
```

### StockReturns

`Ports/Stock/Contracts/StockReturns.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Stock\Contracts\StockReturns
  restock(RestockStock $command): void  // L21
  writeOff(WriteOffStock $command): void  // L27
```

### StoredValueTender

`Ports/StoredValue/Contracts/StoredValueTender.php:34` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Ports\StoredValue\Contracts\StoredValueTender
  applyToQuote(QuoteResult $quote, array $tenders): TenderSettlement  // L42
  hold(HoldStoredValue $command): StoredValueHold  // L51
  capture(CaptureStoredValue $command): StoredValueCapture  // L60
  release(ReleaseStoredValue $command): void  // L69
  refundCredit(RefundToStoredValue $command): StoredValueCredit  // L77
```

### TaxEngine

`Ports/Taxes/Contracts/TaxEngine.php:17` · `проверить атрибуты в исходнике`

```php
interface Commerz\Ports\Taxes\Contracts\TaxEngine
  calculate(CalculateTax $request): CalculatedTax  // L24
```

## Quotes

### CartTransformRule

`Quotes/Contracts/CartTransformRule.php:18` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Quotes\Contracts\CartTransformRule
  key(): string  // L22
  transform(QuoteInput $input): array  // L27
```

### QuotePipeline

`Quotes/Contracts/QuotePipeline.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Quotes\Contracts\QuotePipeline
  run(QuoteInput $input): QuoteResult  // L24
```

### QuoteStage

`Quotes/Contracts/QuoteStage.php:20` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Quotes\Contracts\QuoteStage
  key(): string  // L24
  anchor(): QuoteAnchor  // L26
  position(): StagePosition  // L28
  apply(QuoteState $state): QuoteState  // L30
```

### QuoteStagePolicy

`Quotes/Contracts/QuoteStagePolicy.php:16` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Quotes\Contracts\QuoteStagePolicy
  failurePolicy(): FailurePolicy  // L18
  timeoutMilliseconds(): ?int  // L24
```

## Schema

### CommerzMigration

`Schema/CommerzMigration.php:16` · `kind: SpiKind::Implement, since: '0.1'`

```php
class Commerz\Schema\CommerzMigration extends PackmanMigration
  getConnection(): ?string  // L19
```

### CommerzSchemaSets

`Schema/CommerzSchemaSets.php:30` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Schema\CommerzSchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L32
  sets(): array  // L38
  static forPackage(CommerzOptions|Repository|null $config, string $package, string $name, string $path, int $version = 1): SchemaSet  // L51
  static governMigrations(Application $app): void  // L91
  static assertConnectionSupported(Application $app): void  // L124
  static migrationPaths(Application $app): array  // L141
```

### Rows

`Schema/Rows.php:18` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Schema\Rows
  static string(object $row, string $column): string  // L20
  static nullableString(object $row, string $column): ?string  // L27
  static int(object $row, string $column): int  // L38
  static nullableInt(object $row, string $column): ?int  // L45
  static bool(object $row, string $column): bool  // L56
  static nullableBool(object $row, string $column): ?bool  // L63
  static json(object $row, string $column): array  // L75
  static strings(object $row, string $column): array  // L87
  static localized(object $row, string $column): LocalizedText  // L98
  static date(object $row, string $column): DateTimeImmutable  // L109
```

## Stores

### Channels

`Stores/Contracts/Channels.php:23` · `проверить атрибуты в исходнике`

```php
interface Commerz\Stores\Contracts\Channels
  create(CreateChannel $command): ChannelView  // L29
  update(UpdateChannel $command): ChannelView  // L36
  archive(ArchiveChannel $command): ChannelView  // L39
  find(ChannelId $id): ChannelView  // L42
  list(ListChannels $query): Page  // L45
  assertActive(ChannelId $id, ?Currency $currency = null): ChannelView  // L54
```

### Stores

`Stores/Contracts/Stores.php:19` · `проверить атрибуты в исходнике`

```php
interface Commerz\Stores\Contracts\Stores
  create(CreateStore $command): StoreView  // L22
  update(UpdateStore $command): StoreView  // L25
  archive(ArchiveStore $command): StoreView  // L28
  find(StoreId $id): StoreView  // L31
  list(ListStores $query): Page  // L34
```

## Time

### Clock

`Time/Contracts/Clock.php:14` · `проверить атрибуты в исходнике`

```php
interface Commerz\Time\Contracts\Clock
  now(): DateTimeImmutable  // L16
```

### PgTimestamp

`Time/PgTimestamp.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Time\PgTimestamp
  static format(DateTimeImmutable $instant): string  // L23
  static now(?Clock $clock = null): string  // L28
  static current(?Clock $clock = null): DateTimeImmutable  // L33
```

## Webhooks

### InboundWebhookGateway

`Webhooks/Contracts/InboundWebhookGateway.php:23` · `проверить атрибуты в исходнике`

```php
interface Commerz\Webhooks\Contracts\InboundWebhookGateway
  registerSource(InboundWebhookSource $source, ?InboundWebhookHandler $handler = null): void  // L25
  receive(ReceiveInboundWebhook $webhook, ?InboundWebhookSource $source = null, ?InboundWebhookHandler $handler = null): InboundWebhookResult  // L35
  find(InboundWebhookEventId $id): InboundWebhookPayload  // L42
```

### InboundWebhookHandler

`Webhooks/Contracts/InboundWebhookHandler.php:13` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Webhooks\Contracts\InboundWebhookHandler
  handle(InboundWebhookPayload $event): void  // L15
```

### WebhookSubscriptions

`Webhooks/Contracts/WebhookSubscriptions.php:30` · `проверить атрибуты в исходнике`

```php
interface Commerz\Webhooks\Contracts\WebhookSubscriptions
  create(CreateWebhookSubscription $command): WebhookSubscriptionView  // L33
  update(UpdateWebhookSubscription $command): WebhookSubscriptionView  // L36
  pause(WebhookSubscriptionId $id): WebhookSubscriptionView  // L39
  enable(WebhookSubscriptionId $id): WebhookSubscriptionView  // L46
  delete(WebhookSubscriptionId $id): void  // L49
  find(WebhookSubscriptionId $id): WebhookSubscriptionView  // L52
  list(ListWebhookSubscriptions $query = new ListWebhookSubscriptions): Page  // L55
  enqueue(IntegrationEvent $event): array  // L62
  enqueueFromOutbox(int $limit = 100): int  // L69
  dispatchPending(int $limit = 100): WebhookDispatchReport  // L75
  replay(ReplayWebhookDelivery $command): WebhookDeliveryView  // L83
  findDelivery(WebhookDeliveryId $id): WebhookDeliveryView  // L86
  listDeliveries(ListWebhookDeliveries $query = new ListWebhookDeliveries): Page  // L89
```

### WebhookTransport

`Webhooks/Contracts/WebhookTransport.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Webhooks\Contracts\WebhookTransport
  send(OutboundWebhookRequest $request): WebhookTransportResponse  // L22
```
