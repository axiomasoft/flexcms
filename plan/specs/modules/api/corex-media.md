# axiomasoft/corex-media · исходные типы и методы

`corex@84374d24600ddf9b76261a249f479024417a67a2` · `packages/media/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Attachments

### MediaAttachments

`Attachments/Contracts/MediaAttachments.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Media\Attachments\Contracts\MediaAttachments
  attach(MediaContext $context, AttachmentInput $input): void  // L16
  detach(MediaContext $context, AttachmentInput $input): void  // L18
  usages(MediaContext $context, string $fileId, int $limit = 50): array  // L21
```

## Contracts

### ConversionDriver

`Contracts/ConversionDriver.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Media\Contracts\ConversionDriver
  profile(): ConversionProfile  // L16
  convert(ConversionInput $input): ConversionOutput  // L18
```

### MediaPolicy

`Contracts/MediaPolicy.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Media\Contracts\MediaPolicy
  allows(MediaContext $context, MediaAction $action, MediaSubject $subject): bool  // L16
```

## Conversions

### ConversionOperations

`Conversions/Contracts/ConversionOperations.php:13` · `проверить атрибуты в исходнике`

```php
interface CoreX\Media\Conversions\Contracts\ConversionOperations
  inspect(MediaContext $context, MediaConversionRef $ref): ConversionStatus  // L15
```

## Data

### MediaContext

`Data/MediaContext.php:12` · `проверить атрибуты в исходнике`

```php
class CoreX\Media\Data\MediaContext
  __construct(public TenantContext $tenant, public string $actorKind, public ?string $actorId)  // L14
```

## Files

### MediaLibrary

`Files/Contracts/MediaLibrary.php:16` · `проверить атрибуты в исходнике`

```php
interface CoreX\Media\Files\Contracts\MediaLibrary
  store(MediaContext $context, UploadInput $input): MediaFileRef  // L18
  read(MediaContext $context, string $fileId): MediaReadRef  // L20
  readConversion(MediaContext $context, string $fileId, string $profile): ?MediaReadRef  // L23
  delete(MediaContext $context, string $fileId): DeleteResult  // L25
  requestConversion(MediaContext $context, string $fileId, string $profile): MediaConversionRef  // L27
```

## Laravel

### GdThumbnailDriverFactory

`Laravel/GdThumbnailDriverFactory.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Media\Laravel\GdThumbnailDriverFactory
  make(Application $app): ConversionDriver  // L19
```

### MediaBindingsRegistrar

`Laravel/MediaBindingsRegistrar.php:45` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Media\Laravel\MediaBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L48
  boot(Application $app): void  // L80
```

### UploadedFileSource

`Laravel/UploadedFileSource.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Media\Laravel\UploadedFileSource
  static fromFile(UploadedFile $file): UploadFile  // L17
```

## Пакет

### MediaModule

`MediaModule.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Media\MediaModule extends ModuleDefinition implements WithSchema
  manifest(): ModuleManifest  // L22
  tablePrefix(): string  // L30
  schemaSetProviders(): array  // L36
```

### MediaServiceProvider

`MediaServiceProvider.php:26` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Media\MediaServiceProvider extends ServiceProvider
  register(): void  // L32
  boot(): void  // L54
```
