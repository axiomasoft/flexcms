# axiomasoft/vaulter-media · исходные типы и методы

`vaulter@c773cd10b03888b5bfb1a1b7dca3353f79e9dab7` · `packages/media/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Contracts

### BlobPins

`Contracts/Cas/BlobPins.php:24` · `проверить атрибуты в исходнике`

```php
interface Vaulter\Media\Contracts\Cas\BlobPins
  pin(BlobSnapshot|int|string $blob, string $ownerType, string $referenceKey): void  // L34
  unpin(BlobSnapshot|int|string $blob, string $ownerType, string $referenceKey): void  // L37
  releaseOwner(string $ownerType, ?Closure $keys = null): int  // L46
  countByOwner(): array  // L53
```

### BlobStore

`Contracts/Cas/BlobStore.php:23` · `проверить атрибуты в исходнике`

```php
interface Vaulter\Media\Contracts\Cas\BlobStore
  commit(mixed $stream, BlobScope $scope, ?string $disk = null): BlobSnapshot  // L37
  commitStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): BlobSnapshot  // L40
  read(BlobSnapshot|int|string $blob): mixed  // L48
```

### ContentScanner

`Contracts/Cas/ContentScanner.php:13` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\ContentScanner
  key(): string  // L15
  version(): string  // L17
  scan(ScanInput $input): ScanResult  // L19
```

### ContentStore

`Contracts/Cas/ContentStore.php:19` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\ContentStore
  stage(mixed $stream): StagedObject  // L28
  promote(StagedObject $staged, string $key, ?string $disk = null): void  // L37
  get(string $key, ?string $disk = null): mixed  // L44
  exists(string $key, ?string $disk = null): bool  // L46
  delete(string $key, ?string $disk = null): void  // L48
  keyFor(BlobScope $scope, string $sha256): string  // L54
```

### DirectContentUrlSigner

`Contracts/Cas/DirectContentUrlSigner.php:15` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\DirectContentUrlSigner
  sign(ImmutableContentIdentity $content, DateTimeImmutable $expiresAt): SignedContentUrl  // L17
```

### ListableContentStore

`Contracts/Cas/ListableContentStore.php:26` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\ListableContentStore
  lastModified(string $key, ?string $disk = null): ?int  // L33
  listKeys(?string $disk = null): iterable  // L42
```

### ListableStorageDriver

`Contracts/Cas/ListableStorageDriver.php:25` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\ListableStorageDriver
  lastModified(string $key, ?string $disk = null): ?int  // L33
  listContents(?string $disk = null): iterable  // L42
```

### StagedObject

`Contracts/Cas/StagedObject.php:20` · `проверить атрибуты в исходнике`

```php
interface Vaulter\Media\Contracts\Cas\StagedObject
  path(): string  // L25
  sha256(): string  // L30
  sizeBytes(): int  // L32
  readStream(): mixed  // L39
  discard(): void  // L45
```

### StorageDriver

`Contracts/Cas/StorageDriver.php:20` · `SpiKind::Implement`

```php
interface Vaulter\Media\Contracts\Cas\StorageDriver
  disk(?string $disk = null): Filesystem  // L26
  put(string $key, mixed $stream, ?string $disk = null, bool $ifNoneMatch = false, array $options = []): bool  // L38
  get(string $key, ?string $disk = null): mixed  // L45
  exists(string $key, ?string $disk = null): bool  // L47
  delete(string $key, ?string $disk = null): void  // L49
  temporaryUrl(string $key, DateTimeInterface $expiresAt, ?string $disk = null): ?string  // L55
```

## Encryption

### KeyManagementPort

`Encryption/KeyManagementPort.php:13` · `SpiKind::Implement`

```php
interface Vaulter\Media\Encryption\KeyManagementPort
  wrap(#[SensitiveParameter] string $dek): array  // L16
  unwrap(int|string $keyId, string $wrappedDek): string  // L18
```

## Errors

### MediaProblemDefinitions

`Errors/MediaProblemDefinitions.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Media\Errors\MediaProblemDefinitions implements ProblemDefinitionProvider
  definitions(): iterable  // L24
```

## Пакет

### MediaModule

`MediaModule.php:49` · `проверить атрибуты в исходнике`

```php
class Vaulter\Media\MediaModule implements ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithModuleRuntime, WithSchema, WithSlots
  manifest(): PluginManifest  // L58
  register(PluginRegistrar $registrar): void  // L69
  configRoot(): string  // L72
  defaultConfigPath(): string  // L78
  optionsClass(): string  // L84
  tablePrefix(): string  // L90
  tableNouns(): array  // L97
  migrationPath(): string  // L103
  schemaSetProviders(): array  // L110
  schemaComponents(): array  // L117
  definedCapabilities(): array  // L124
  providedCapabilities(): array  // L134
  slotContributions(): array  // L144
  healthChecks(): array  // L154
  problemProviders(): array  // L164
  moduleRuntime(): PluginModuleSpec  // L169
```

## Providers

### BindingsRegistrar

`Providers/BindingsRegistrar.php:29` · `проверить атрибуты в исходнике`

```php
class Vaulter\Media\Providers\BindingsRegistrar implements ModuleBindings
  register(Application $app): void  // L31
  boot(Application $app): void  // L67
```

### MediaPackageRegistrar

`Providers/MediaPackageRegistrar.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Media\Providers\MediaPackageRegistrar implements PackageRegistrar
  register(Application $app): void  // L22
  boot(Application $app): void  // L29
```

### SchedulingRegistrar

`Providers/SchedulingRegistrar.php:16` · `проверить атрибуты в исходнике`

```php
class Vaulter\Media\Providers\SchedulingRegistrar implements ModuleSchedule
  define(Schedule $schedule, Repository $config): void  // L25
  static frequencies(Repository $config): array  // L35
```

## Schema

### MediaSchemaSets

`Schema/MediaSchemaSets.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Media\Schema\MediaSchemaSets implements SchemaSetProvider
  sets(): array  // L22
```

## Testing

### ContentScannerContractTests

`Testing/Contracts/ContentScannerContractTests.php:36` · `проверить атрибуты в исходнике`

```php
class Vaulter\Media\Testing\Contracts\ContentScannerContractTests
  assertContentScannerContract(ContentScanner $scanner, array $samples): void  // L47
  assertUnreadableBytesAreNeverClean(ContentScanner $scanner): void  // L84
```

### StorageDriverContractTests

`Testing/Contracts/StorageDriverContractTests.php:17` · `проверить атрибуты в исходнике`

```php
trait Vaulter\Media\Testing\Contracts\StorageDriverContractTests
  assertStorageDriverContract(StorageDriver $driver, ?string $disk = null): void  // L19
```

## Пакет

### VaulterMediaServiceProvider

`VaulterMediaServiceProvider.php:19` · `проверить атрибуты в исходнике`

```php
class Vaulter\Media\VaulterMediaServiceProvider extends ServiceProvider
  register(): void  // L33
  boot(): void  // L42
```
