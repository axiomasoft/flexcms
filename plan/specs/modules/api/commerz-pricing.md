# axiomasoft/commerz-pricing · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/pricing/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Calculation

### TaxCalculator

`Calculation/Contracts/TaxCalculator.php:21` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Pricing\Calculation\Contracts\TaxCalculator
  key(): string  // L26
  calculate(TaxRequest $request): TaxResult  // L33
```

## Laravel

### PricingRegistrar

`Laravel/Registrars/PricingRegistrar.php:45` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Pricing\Laravel\Registrars\PricingRegistrar implements PackageRegistrar
  register(Application $app): void  // L50
```

## Markets

### Markets

`Markets/Contracts/Markets.php:30` · `проверить атрибуты в исходнике`

```php
interface Commerz\Pricing\Markets\Contracts\Markets
  create(CreateMarket $command): MarketView  // L38
  update(UpdateMarket $command): MarketView  // L45
  setCountries(SetMarketCountries $command): MarketView  // L51
  archive(ArchiveMarket $command): MarketView  // L54
  restore(RestoreMarket $command): MarketView  // L57
  find(MarketId $id): MarketView  // L60
  findByCode(string $code): MarketView  // L63
  resolveForCountry(ChannelId $channel, string $country): ?MarketView  // L66
  list(ListMarkets $query): Page  // L69
```

## Panels

### PriceListsPanel

`Panels/PriceListsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Pricing\Panels\PriceListsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### TaxRatesPanel

`Panels/TaxRatesPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Pricing\Panels\TaxRatesPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### TaxZonesPanel

`Panels/TaxZonesPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Pricing\Panels\TaxZonesPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

## PriceLists

### PriceLists

`PriceLists/Contracts/PriceLists.php:28` · `проверить атрибуты в исходнике`

```php
interface Commerz\Pricing\PriceLists\Contracts\PriceLists
  create(CreatePriceList $command): PriceListView  // L36
  update(UpdatePriceList $command): PriceListView  // L39
  assignChannels(AssignPriceListChannels $command): PriceListView  // L48
  unassignChannels(UnassignPriceListChannels $command): PriceListView  // L55
  archive(ArchivePriceList $command): PriceListView  // L58
  restore(RestorePriceList $command): PriceListView  // L61
  find(PriceListId $id): PriceListView  // L64
  list(ListPriceLists $query): Page  // L67
```

## Prices

### Prices

`Prices/Contracts/Prices.php:31` · `проверить атрибуты в исходнике`

```php
interface Commerz\Pricing\Prices\Contracts\Prices
  set(SetPrice $command): PriceView  // L38
  setMany(SetPrices $command): array  // L49
  reschedule(ReschedulePrice $command): PriceView  // L56
  remove(RemovePrice $command): void  // L58
  list(ListPrices $query): Page  // L61
  resolveMany(array $requests, CommerceContext $context): array  // L72
  explain(ExplainPrice $query): PriceExplanation  // L75
  history(ListPriceHistory $query): array  // L82
```

### StagedPrices

`Prices/Contracts/StagedPrices.php:30` · `проверить атрибуты в исходнике`

```php
interface Commerz\Pricing\Prices\Contracts\StagedPrices
  stage(StagePrice $command): StagedPriceView  // L35
  stageMany(StagePrices $command): array  // L42
  simulate(SimulateStagedPrices $query): StagedPriceSimulation  // L48
  publish(PublishStagedPrices $command): array  // L57
  discard(DiscardStagedPrices $command): array  // L66
  find(StagedPriceId $id): StagedPriceView  // L69
  list(ListStagedPrices $query): Page  // L72
```

## Schema

### PricingSchemaSets

`Schema/PricingSchemaSets.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Pricing\Schema\PricingSchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L21
  sets(): array  // L27
```

## Taxes

### Taxes

`Taxes/Contracts/Taxes.php:28` · `проверить атрибуты в исходнике`

```php
interface Commerz\Pricing\Taxes\Contracts\Taxes
  defineClass(DefineTaxClass $command): TaxClassView  // L31
  defineZone(DefineTaxZone $command): TaxZoneView  // L37
  setZoneMembers(SetTaxZoneMembers $command): TaxZoneView  // L45
  setRate(SetTaxRate $command): TaxRateView  // L53
  rescheduleRate(RescheduleTaxRate $command): TaxRateView  // L59
  removeRate(RemoveTaxRate $command): void  // L62
  listClasses(): array  // L65
  listZones(): array  // L68
  listRates(ListTaxRates $query): array  // L75
  zoneFor(Address $address): ?TaxZoneView  // L81
```
