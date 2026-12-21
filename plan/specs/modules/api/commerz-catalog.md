# axiomasoft/commerz-catalog · исходные типы и методы

`commerz@949a8bd7e8e561fb13c15ef90a65c52df29b1f7a` · `packages/catalog/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Attributes

### AttributeType

`Attributes/Contracts/AttributeType.php:17` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Catalog\Attributes\Contracts\AttributeType
  key(): string  // L22
  configVersion(): int  // L25
  usesChoices(): bool  // L28
  config(array $config): array  // L38
  normalize(mixed $input, AttributeDefinition $definition): string|int|bool|array  // L48
  index(string|int|bool|array $value, AttributeDefinition $definition): array  // L56
  operators(): array  // L59
```

### Attributes

`Attributes/Contracts/Attributes.php:23` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Attributes\Contracts\Attributes
  define(DefineAttribute $command): AttributeView  // L30
  update(UpdateAttribute $command): AttributeView  // L37
  addChoices(AddAttributeChoices $command): AttributeView  // L44
  find(AttributeId $id): AttributeView  // L47
  findByCode(string $code): AttributeView  // L50
  list(ListAttributes $query): Page  // L53
```

## Brands

### Brands

`Brands/Contracts/Brands.php:21` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Brands\Contracts\Brands
  create(CreateBrand $command): BrandView  // L24
  update(UpdateBrand $command): BrandView  // L27
  archive(ArchiveBrand $command): BrandView  // L30
  find(BrandId $id): BrandView  // L33
  findByCode(string $code): BrandView  // L36
  list(ListBrands $query): Page  // L39
```

## Categories

### Categories

`Categories/Contracts/Categories.php:27` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Categories\Contracts\Categories
  create(CreateCategory $command): CategoryView  // L30
  update(UpdateCategory $command): CategoryView  // L33
  move(MoveCategory $command): CategoryView  // L36
  archive(ArchiveCategory $command): CategoryView  // L39
  find(CategoryId $id): CategoryView  // L42
  findByCode(string $code): CategoryView  // L45
  list(ListCategories $query): Page  // L48
  assign(AssignProductCategories $command): array  // L55
  ofProduct(ProductId $product): array  // L62
```

## Collections

### Collections

`Collections/Contracts/Collections.php:34` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Collections\Contracts\Collections
  create(CreateCollection $command): CollectionView  // L37
  update(UpdateCollection $command): CollectionView  // L40
  archive(ArchiveCollection $command): CollectionView  // L43
  find(CollectionId $id): CollectionView  // L46
  findByCode(string $code): CollectionView  // L49
  list(ListCollections $query): Page  // L52
  setProducts(SetCollectionProducts $command): array  // L61
  putProducts(PutCollectionProducts $command): array  // L70
  removeProducts(RemoveCollectionProducts $command): void  // L77
  products(ListCollectionProducts $query): Page  // L86
  ofProduct(ProductId $product): array  // L95
```

## Laravel

### CatalogRegistrar

`Laravel/Registrars/CatalogRegistrar.php:59` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Laravel\Registrars\CatalogRegistrar implements PackageRegistrar
  register(Application $app): void  // L62
  boot(Application $app): void  // L98
```

## Listings

### Listings

`Listings/Contracts/Listings.php:24` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Listings\Contracts\Listings
  publish(PublishProduct $command): ListingView  // L27
  unpublish(UnpublishProduct $command): ListingView  // L30
  find(ProductId $product, ChannelId $channel): ListingView  // L33
  ofProduct(ProductId $product): array  // L40
```

## Media

### Media

`Media/Contracts/Media.php:21` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Media\Contracts\Media
  attach(AttachAsset $command): AssetAttachmentView  // L24
  update(UpdateAssetAttachment $command): AssetAttachmentView  // L27
  detach(DetachAsset $command): void  // L30
  find(AssetAttachmentId $id): AssetAttachmentView  // L33
  ofProduct(ListProductAssets $query): array  // L40
```

## Options

### Options

`Options/Contracts/Options.php:21` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Options\Contracts\Options
  define(DefineOption $command): OptionView  // L24
  addValues(AddOptionValues $command): OptionView  // L30
  update(UpdateOption $command): OptionView  // L36
  find(OptionId $id): OptionView  // L39
  findByCode(string $code): OptionView  // L42
  list(ListOptions $query): Page  // L45
```

## Panels

### AttributesPanel

`Panels/AttributesPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Panels\AttributesPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### CategoriesPanel

`Panels/CategoriesPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Panels\CategoriesPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### ProductsPanel

`Panels/ProductsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Panels\ProductsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

### VariantsPanel

`Panels/VariantsPanel.php:22` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Panels\VariantsPanel implements PanelProvider
  __construct(private ?Container $container = null)  // L27
  descriptor(): PanelDescriptor  // L30
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L43
```

## ProductTypes

### ProductKind

`ProductTypes/Contracts/ProductKind.php:13` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Catalog\ProductTypes\Contracts\ProductKind
  key(): string  // L17
  sellableKind(): SellableKind  // L20
  requiresShipping(): bool  // L23
```

### ProductTypes

`ProductTypes/Contracts/ProductTypes.php:25` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\ProductTypes\Contracts\ProductTypes
  create(CreateProductType $command): ProductTypeView  // L34
  update(UpdateProductType $command): ProductTypeView  // L42
  archive(ArchiveProductType $command): ProductTypeView  // L45
  find(ProductTypeId $id): ProductTypeView  // L48
  findByCode(string $code): ProductTypeView  // L51
  list(ListProductTypes $query): Page  // L54
```

## Products

### Products

`Products/Contracts/Products.php:37` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Products\Contracts\Products
  create(CreateProduct $command): ProductView  // L43
  update(UpdateProduct $command): ProductView  // L46
  setAttributes(SetProductAttributes $command): ProductView  // L52
  archive(ArchiveProduct $command): ProductView  // L55
  find(ProductId $id): ProductView  // L58
  findByHandle(string $handle): ProductView  // L61
  upsertMany(UpsertProducts $command): UpsertProductsResult  // L70
  list(ListProducts $query): Page  // L77
```

## Projection

### StorefrontProjection

`Projection/Contracts/StorefrontProjection.php:20` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Projection\Contracts\StorefrontProjection
  find(ChannelId $channel, string $locale, ProductId $product): ?StorefrontProductView  // L23
  get(ChannelId $channel, string $locale, ProductId $product): StorefrontProductView  // L30
  findByHandle(ChannelId $channel, string $locale, string $handle): ?StorefrontProductView  // L33
  list(ListStorefrontProducts $query): Page  // L36
  projectProduct(ProductId $product, ?ChannelId $channel = null): int  // L42
  projectChannel(ChannelId $channel): int  // L48
```

## Relations

### ProductRelations

`Relations/Contracts/ProductRelations.php:21` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Relations\Contracts\ProductRelations
  add(AddProductRelation $command): ProductRelationView  // L24
  remove(RemoveProductRelation $command): void  // L27
  replace(ReplaceProductRelations $command): array  // L34
  ofProduct(ListProductRelations $query): array  // L41
  inverseOf(ProductId $targetProduct, ?ProductRelationType $type = null): array  // L48
```

## Routes

### UrlRoutes

`Routes/Contracts/UrlRoutes.php:19` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Routes\Contracts\UrlRoutes
  assignCanonical(AssignCanonicalSlug $command): UrlRouteView  // L22
  resolve(ResolveRoute $query): CanonicalRoute|RedirectRoute  // L25
  findCanonical(ChannelId $channel, string $locale, string $entityType, string $entityId): UrlRouteView  // L28
  forEntity(string $entityType, string $entityId, ?ChannelId $channel = null, ?string $locale = null): array  // L31
```

## Schema

### CatalogSchemaSets

`Schema/CatalogSchemaSets.php:19` · `kind: SpiKind::Call, since: '0.1'`

```php
class Commerz\Catalog\Schema\CatalogSchemaSets implements SchemaSetProvider
  __construct(private ?Repository $config = null)  // L21
  sets(): array  // L27
```

## Search

### CatalogSearchPort

`Search/Contracts/CatalogSearchPort.php:26` · `kind: SpiKind::Implement, since: '0.1'`

```php
interface Commerz\Catalog\Search\Contracts\CatalogSearchPort
  search(CatalogSearchQuery $query): CatalogSearchResult  // L33
  indexProducts(array $productIds): void  // L40
  removeProducts(array $productIds): void  // L47
```

## Variants

### Variants

`Variants/Contracts/Variants.php:40` · `проверить атрибуты в исходнике`

```php
interface Commerz\Catalog\Variants\Contracts\Variants
  create(CreateVariant $command): VariantView  // L46
  generate(GenerateVariants $command): GeneratedVariants  // L54
  update(UpdateVariant $command): VariantView  // L57
  setAttributes(SetVariantAttributes $command): VariantView  // L63
  archive(ArchiveVariant $command): VariantView  // L66
  restore(RestoreVariant $command): VariantView  // L69
  find(VariantId $id): VariantView  // L72
  findBySku(string $sku): VariantView  // L75
  upsertMany(UpsertVariants $command): UpsertVariantsResult  // L84
  list(ListVariants $query): Page  // L91
```
