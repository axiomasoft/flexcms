# axiomasoft/commerz-inventory · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/inventory/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Allocation

### AllocationStrategy

`Allocation/Contracts/AllocationStrategy.php:20` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Inventory\Allocation\Contracts\AllocationStrategy
  key(): string  // L24
  allocate(AllocationRequest $request): AllocationPlan  // L26
  capacity(AllocationNeed $need, array $sources): ?int  // L33
```

### OrderRouter

`Allocation/Contracts/OrderRouter.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Allocation\Contracts\OrderRouter
  route(OrderRoutingRequest $request): OrderRoutingResult  // L20
```

## Items

### StockItems

`Items/Contracts/StockItems.php:29` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Items\Contracts\StockItems
  create(CreateStockItem $command): StockItemView  // L32
  update(UpdateStockItem $command): StockItemView  // L35
  archive(ArchiveStockItem $command): StockItemView  // L38
  restore(RestoreStockItem $command): StockItemView  // L41
  find(StockItemId $id): StockItemView  // L44
  findBySku(string $sku): StockItemView  // L47
  list(ListStockItems $query): Page  // L50
  link(LinkSellable $command): StockLinkView  // L53
  unlink(UnlinkSellable $command): void  // L55
  links(ListLinks $query): Page  // L58
```

## Laravel

### InventoryCoreRegistrar

`Laravel/Registrars/InventoryCoreRegistrar.php:27` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Inventory\Laravel\Registrars\InventoryCoreRegistrar implements PackageRegistrar
  register(Application $app): void  // L30
  boot(Application $app): void  // L44
```

### InventoryPortsRegistrar

`Laravel/Registrars/InventoryPortsRegistrar.php:44` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Inventory\Laravel\Registrars\InventoryPortsRegistrar implements PackageRegistrar
  register(Application $app): void  // L49
```

## Locations

### Locations

`Locations/Contracts/Locations.php:23` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Locations\Contracts\Locations
  create(CreateLocation $command): LocationView  // L26
  update(UpdateLocation $command): LocationView  // L29
  archive(ArchiveLocation $command): LocationView  // L32
  restore(RestoreLocation $command): LocationView  // L35
  find(LocationId $id): LocationView  // L38
  findByCode(string $code): LocationView  // L41
  list(ListLocations $query): Page  // L44
```

## Movements

### Movements

`Movements/Contracts/Movements.php:14` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Movements\Contracts\Movements
  list(ListMovements $query): Page  // L17
```

## Panels

### StockLevelsPanel

`Panels/StockLevelsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Inventory\Panels\StockLevelsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### StockLocationsPanel

`Panels/StockLocationsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Inventory\Panels\StockLocationsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

## Reservations

### Reservations

`Reservations/Contracts/Reservations.php:29` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Reservations\Contracts\Reservations extends StockReservations
  reserve(ReserveStock $command): ReservationResult  // L36
  consume(ConsumeReservation $command): void  // L46
  find(string $demand): ReservationView  // L49
  expire(ExpireReservations $command): int  // L52
```

## Schema

### InventorySchemaSets

`Schema/InventorySchemaSets.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Inventory\Schema\InventorySchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L21
  sets(): array  // L27
```

## Sources

### StockSources

`Sources/Contracts/StockSources.php:18` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Sources\Contracts\StockSources
  assign(AssignSource $command): StockSourceView  // L21
  unassign(UnassignSource $command): void  // L23
  list(ChannelId $channel): array  // L30
```

## Stock

### StockLevels

`Stock/Contracts/StockLevels.php:32` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Stock\Contracts\StockLevels
  receive(ReceiveStock $command): StockLevelView  // L35
  adjust(AdjustStock $command): StockLevelView  // L38
  count(CountStock $command): StockLevelView  // L41
  setSafetyStock(SetSafetyStock $command): StockLevelView  // L44
  level(StockItemId $item, LocationId $location): StockLevelView  // L47
  list(ListStockLevels $query): Page  // L50
```

## Transfers

### Transfers

`Transfers/Contracts/Transfers.php:34` · `проверить атрибуты в исходнике`

```php
interface Commerz\Inventory\Transfers\Contracts\Transfers
  create(CreateTransfer $command): TransferView  // L43
  dispatch(DispatchTransfer $command): TransferView  // L50
  receive(ReceiveTransfer $command): TransferView  // L59
  cancel(CancelTransfer $command): TransferView  // L67
  find(TransferId $id): TransferView  // L70
  list(ListTransfers $query): Page  // L73
```
