# axiomasoft/corex-panels · исходные типы и методы

`corex@84374d24600ddf9b76261a249f479024417a67a2` · `packages/panels/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Contracts

### SavedViewInventory

`Contracts/SavedViewInventory.php:18` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Panels\Contracts\SavedViewInventory extends ReferenceExclusion
  connection(DataScope $scope): ConnectionInterface  // L21
  scopes(DataScope $scope): array  // L25
  targets(DataScope $scope, ViewContext $context, string $operation, ?string $id, ?SaveViewInput $input): array  // L31
```

## Laravel

### PanelContexts

`Laravel/PanelContexts.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Panels\Laravel\PanelContexts
  static forUser(RequestContext $request): PanelContext  // L19
  static savedViewsForUser(RequestContext $request): ViewContext  // L28
```

## Пакет

### PanelsServiceProvider

`PanelsServiceProvider.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Panels\PanelsServiceProvider extends ServiceProvider
  register(): void  // L27
```
