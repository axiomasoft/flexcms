# axiomasoft/packman-filament · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/filament/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Contracts

### FilamentPanelPlugin

`Contracts/FilamentPanelPlugin.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Filament\Contracts\FilamentPanelPlugin extends Plugin
  getGuardPanel(): ?string  // L17
  isEnforced(): bool  // L19
  getExclude(): array  // L24
  getAbilities(): array  // L29
```

### FilamentSurfaceGate

`Contracts/FilamentSurfaceGate.php:23` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Filament\Contracts\FilamentSurfaceGate
  authorizeResource(string $resource, string|UnitEnum $action, ?Model $record, FilamentPanelPlugin $plugin): Response  // L28
  authorizeRelationManager(string $relationManager, string|UnitEnum $action, ?Model $record, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response  // L39
  authorizePage(string $page, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response  // L51
  authorizeWidget(string $widget, FilamentPanelPlugin $plugin, ?Closure $otherwise = null): Response  // L61
  scopeVisibleQuery(string $resource, Builder $query, FilamentPanelPlugin $plugin): Builder  // L74
  beforeGate(?object $user, string $ability, array $arguments, FilamentPanelPlugin $plugin): ?bool  // L83
  resolveRelationAbility(string $relationManager, FilamentPanelPlugin $plugin): ?string  // L95
  canExport(FilamentPanelPlugin $plugin): bool  // L103
```

## Laravel

### FilamentBindingsRegistrar

`Laravel/FilamentBindingsRegistrar.php:29` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Filament\Laravel\FilamentBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L32
  boot(Application $app): void  // L63
```

### FilamentSecurityRegistrar

`Laravel/FilamentSecurityRegistrar.php:41` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Filament\Laravel\FilamentSecurityRegistrar implements PackageRegistrar
  register(Application $app): void  // L49
  boot(Application $app): void  // L57
```

## Пакет

### PackmanFilamentServiceProvider

`PackmanFilamentServiceProvider.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Filament\PackmanFilamentServiceProvider extends ServiceProvider
  register(): void  // L28
  boot(): void  // L34
```
