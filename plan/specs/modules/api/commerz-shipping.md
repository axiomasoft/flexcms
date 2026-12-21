# axiomasoft/commerz-shipping · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/shipping/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Bookings

### Bookings

`Bookings/Contracts/Bookings.php:16` · `проверить атрибуты в исходнике`

```php
interface Commerz\Shipping\Bookings\Contracts\Bookings
  find(string $reference): BookingView  // L19
  list(ListBookings $query): Page  // L26
  erasePersonalData(array $references): int  // L34
```

## Carriers

### Carrier

`Carriers/Contracts/Carrier.php:15` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Shipping\Carriers\Contracts\Carrier
  key(): string  // L20
  book(CarrierBooking $booking): BookedShipment  // L30
  find(CarrierBooking $booking): ?BookedShipment  // L37
```

## Laravel

### ShippingRegistrar

`Laravel/Registrars/ShippingRegistrar.php:41` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Shipping\Laravel\Registrars\ShippingRegistrar implements PackageRegistrar
  register(Application $app): void  // L44
  boot(Application $app): void  // L69
```

## Methods

### Methods

`Methods/Contracts/Methods.php:31` · `проверить атрибуты в исходнике`

```php
interface Commerz\Shipping\Methods\Contracts\Methods
  create(CreateMethod $command): MethodView  // L39
  update(UpdateMethod $command): MethodView  // L45
  setRates(SetMethodRates $command): MethodView  // L54
  assignChannels(AssignMethodChannels $command): MethodView  // L62
  unassignChannels(UnassignMethodChannels $command): MethodView  // L65
  enable(EnableMethod $command): MethodView  // L68
  disable(DisableMethod $command): MethodView  // L71
  archive(ArchiveMethod $command): MethodView  // L74
  find(MethodId $id): MethodView  // L77
  findByCode(string $code): MethodView  // L80
  list(ListMethods $query): Page  // L83
```

## Options

### ShippingOptions

`Options/Contracts/ShippingOptions.php:20` · `проверить атрибуты в исходнике`

```php
interface Commerz\Shipping\Options\Contracts\ShippingOptions
  list(DeliveryRequest $request): array  // L29
  explain(DeliveryRequest $request): OptionsExplanation  // L36
```

## Packing

### ParcelPacker

`Packing/Contracts/ParcelPacker.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Shipping\Packing\Contracts\ParcelPacker
  key(): string  // L22
  pack(PackingRequest $request): PackingResult  // L25
```

## Panels

### CarriersPanel

`Panels/CarriersPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Shipping\Panels\CarriersPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### ShippingMethodsPanel

`Panels/ShippingMethodsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Shipping\Panels\ShippingMethodsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L37
  descriptor(): PanelDescriptor  // L40
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L53
```

### ShippingZonesPanel

`Panels/ShippingZonesPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Shipping\Panels\ShippingZonesPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

## PickupPoints

### PickupPoints

`PickupPoints/Contracts/PickupPoints.php:23` · `проверить атрибуты в исходнике`

```php
interface Commerz\Shipping\PickupPoints\Contracts\PickupPoints
  upsert(UpsertPickupPoint $command): PickupPointView  // L25
  enable(string $provider, string $code): PickupPointView  // L28
  disable(string $provider, string $code): PickupPointView  // L31
  archive(string $provider, string $code): PickupPointView  // L34
  findView(string $provider, string $code): PickupPointView  // L37
  find(string $pointId, CommerceContext $context, ?string $provider = null): PickupPoint  // L40
  search(PickupPointQuery $query): array  // L47
  validateSelection(PickupPointDestination $destination, Parcel $parcel, CommerceContext $context, array $items = []): PickupPoint  // L57
```

### DatabasePickupPointProvider

`PickupPoints/Internal/DatabasePickupPointProvider.php:29` · `проверить атрибуты в исходнике`

```php
class Commerz\Shipping\PickupPoints\Internal\DatabasePickupPointProvider implements PickupPointProvider
  __construct(private ConnectionResolverInterface $connections, private CommerzOptions $config, private TableNames $tables)  // L33
  key(): string  // L39
  search(PickupPointQuery $query): array  // L44
  find(string $pointId, CommerceContext $context): ?PickupPoint  // L83
  static hydrateView(object $row): PickupPointView  // L94
```

## Rates

### DeliveryRate

`Rates/Contracts/DeliveryRate.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Shipping\Rates\Contracts\DeliveryRate
  key(): string  // L22
  version(): int  // L25
  normalize(RateParams $params, RateScope $scope): RateParams  // L32
  upgrade(RateParams $params, int $fromVersion): RateParams  // L39
  price(RateInput $input): RatePrice  // L42
```

## Schema

### ShippingSchemaSets

`Schema/ShippingSchemaSets.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Shipping\Schema\ShippingSchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L21
  sets(): array  // L27
```

## Zones

### Zones

`Zones/Contracts/Zones.php:24` · `проверить атрибуты в исходнике`

```php
interface Commerz\Shipping\Zones\Contracts\Zones
  create(CreateZone $command): ZoneView  // L30
  update(UpdateZone $command): ZoneView  // L33
  setMembers(SetZoneMembers $command): ZoneView  // L41
  archive(ArchiveZone $command): ZoneView  // L44
  restore(RestoreZone $command): ZoneView  // L47
  find(ZoneId $id): ZoneView  // L50
  list(ListZones $query): Page  // L53
```
