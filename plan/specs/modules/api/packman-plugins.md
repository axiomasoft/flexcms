# axiomasoft/packman-plugins · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/plugins/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Concerns

### RegistersNothing

`Concerns/RegistersNothing.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Plugins\Concerns\RegistersNothing
  register(PluginRegistrar $registrar): void  // L18
```

## Contracts

### Capabilities

`Contracts/Contributions/Capabilities.php:14` · `проверить атрибуты в исходнике`

```php
interface Packman\Plugins\Contracts\Contributions\Capabilities
  has(string $contract): bool  // L17
  require(string $contract): object  // L29
  all(string $contract): array  // L39
```

### Contributions

`Contracts/Contributions/Contributions.php:14` · `проверить атрибуты в исходнике`

```php
interface Packman\Plugins\Contracts\Contributions\Contributions
  get(string $kind, string $key, string $interface): object  // L24
  has(string $kind, string $key): bool  // L26
  keys(string $kind): array  // L33
```

### DeclaredContributions

`Contracts/Contributions/DeclaredContributions.php:16` · `проверить атрибуты в исходнике`

```php
interface Packman\Plugins\Contracts\Contributions\DeclaredContributions
  kinds(): array  // L19
  contributions(): array  // L22
  capabilityDefinitions(): array  // L25
  capabilityProviders(): array  // L28
  slotDefinitions(): array  // L31
  slotContributions(): array  // L34
```

### Extensions

`Contracts/Contributions/Extensions.php:15` · `проверить атрибуты в исходнике`

```php
interface Packman\Plugins\Contracts\Contributions\Extensions
  contributions(string $slot): array  // L21
  resolve(string $slot): array  // L29
  handlerKeys(string $slot): array  // L35
  handler(string $slot, string $key): object  // L45
  handlerClass(string $slot, string $key): string  // L53
```

### ExtensionPlugin

`Contracts/Registry/ExtensionPlugin.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Plugins\Contracts\Registry\ExtensionPlugin
  manifest(): PluginManifest  // L19
  register(PluginRegistrar $registrar): void  // L21
```

### PluginActivationGate

`Contracts/Registry/PluginActivationGate.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Plugins\Contracts\Registry\PluginActivationGate
  isEnabled(string $pluginId): bool  // L17
```

### PluginInspector

`Contracts/Registry/PluginInspector.php:15` · `проверить атрибуты в исходнике`

```php
interface Packman\Plugins\Contracts\Registry\PluginInspector
  describe(): array  // L18
  slots(): array  // L21
  slotContributions(): array  // L24
  disabledIds(): array  // L27
  facetsOf(string $pluginId): ?ExtensionFacetProfile  // L29
```

## Data

### CapabilityProvider

`Data/Capabilities/CapabilityProvider.php:13` · `проверить атрибуты в исходнике`

```php
class Packman\Plugins\Data\Capabilities\CapabilityProvider
  __construct(public string $contract, public string $pluginId, public ?string $implementation = null, public ?string $configKey = null, public ?string $default = null)  // L20
  static fromClass(string $contract, string $pluginId, string $implementation): self  // L32
  static providesFromConfig(string $contract, string $pluginId, string $configKey, ?string $default = null): self  // L41
  fromConfig(): bool  // L46
```

## Laravel

### ExtensionRegistrar

`Laravel/ExtensionRegistrar.php:43` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Plugins\Laravel\ExtensionRegistrar implements PackageRegistrar
  static builtIn(string ...$plugins): void  // L46
  static builtInFor(ContainerContract $container, string ...$plugins): void  // L52
  static addActivationGate(ContainerContract $container, string $gate): void  // L62
  static activationGateFor(ContainerContract $container, ?string $except = null): ?PluginActivationGate  // L68
  static hasPendingPlugins(Application $app): bool  // L80
  register(Application $app): void  // L115
  boot(Application $app): void  // L155
```

### PluginRegistrar

`Laravel/PluginRegistrar.php:26` · `проверить атрибуты в исходнике`

```php
class Packman\Plugins\Laravel\PluginRegistrar
  __construct(private PluginDeclarations $declarations, public string $pluginId)  // L30
  static collect(ExtensionPlugin $plugin): DeclaredContributions  // L32
  declareKind(ContributionKind $kind): void  // L37
  contribute(string $kind, object|string $contribution): void  // L48
  defineCapability(string $contract, Cardinality $cardinality = Cardinality::RequiredSingle): self  // L55
  provides(string $contract, string $implementation): self  // L67
  providesFromConfig(string $contract, string $configKey, ?string $default = null): self  // L79
  defineSlot(string $contract, SlotKind $kind, Cardinality $cardinality = Cardinality::Many, bool $shared = false): self  // L88
  contributeSlot(string $slot, string $id, string $implementation, int $priority = 0, ?string $key = null): self  // L100
```

### PluginsServiceProvider

`Laravel/PluginsServiceProvider.php:15` · `проверить атрибуты в исходнике`

```php
class Packman\Plugins\Laravel\PluginsServiceProvider extends ServiceProvider
  register(): void  // L28
  boot(): void  // L41
```
