# Декларации модулей и типы значений (SDK)

[Все пакеты](README.md) · [`core/sdk`](../../core/sdk)

Описывает атрибуты операций, разрешения, настройки, размещения компонентов и иерархии без загрузки приложения. Вызов зарегистрированной операции выполняет [Operations](operations.md).

## Пример

Соберите иерархический путь по меткам. [`LtreePathCodec`](../../core/sdk/src/Hierarchy/LtreePathCodec.php) проверяет длину, глубину и допустимые символы.

```php
$path = LtreePathCodec::encode(['teams', 'north']);
$parent = LtreePathCodec::parentPath($path); // teams
```

## Типичная ошибка и защита

Сравнение строковым префиксом смешивает `teams.north` с `teams.northeast`. Сравнивайте границы меток, проверяйте путь при приёме и отдельно запрашивайте право доступа к области.

## Стоимость

Кодек проверяет каждую метку без SQL. Ограничивайте глубину при разборе внешнего ввода, особенно при пакетных перемещениях.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/sdk`](../../core/sdk/composer.json) · `foundation` · `library` |
| Провайдеры Laravel | — |
| Модуль Packman | — |
| Зависит от | — |
| Нужен пакетам | [admin-kit](admin-kit.md), [foundation](foundation.md), [kernel](kernel.md), [operations](operations.md), [panels](panels.md), [runtime](runtime.md), [content](content.md), [forms](forms.md), [publication](publication.md), [seo](seo.md) |
| Остальные требования | `ext-json *`, `php >=8.5 <8.7` |
| Файлы Events | [`ConsumerRegistration`](../../core/sdk/src/Events/ConsumerRegistration.php) |

### Интерфейсы

- `Access` · [`PermissionCatalogContributor`](../../core/sdk/src/Access/PermissionCatalogContributor.php)
- `Entity` · [`EntityTypeContributor`](../../core/sdk/src/Entity/EntityTypeContributor.php)
- `src` · [`ModuleContract`](../../core/sdk/src/ModuleContract.php)
- `Operations` · [`JsonSchemaValueObject`](../../core/sdk/src/Operations/JsonSchemaValueObject.php)
- `Placements` · [`WithPlacements`](../../core/sdk/src/Placements/WithPlacements.php)
- `Settings` · [`SettingsDtoContract`](../../core/sdk/src/Settings/SettingsDtoContract.php), [`SettingsScopeHierarchy`](../../core/sdk/src/Settings/SettingsScopeHierarchy.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (14)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Feature/Filament/SettingsClusterSearchTest.php`](../../tests/Feature/Filament/SettingsClusterSearchTest.php)
- [`tests/Feature/Operations/IdempotencyDraft09Test.php`](../../tests/Feature/Operations/IdempotencyDraft09Test.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Operations/OperationBindingTest.php`](../../tests/Unit/Core/Operations/OperationBindingTest.php)
- [`tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php`](../../tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Operations/TypedOperationTest.php`](../../tests/Unit/Core/Operations/TypedOperationTest.php)
- [`tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php`](../../tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php)
- [`tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php`](../../tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php)
- [`tests/Unit/Core/Sdk/SdkContractsTest.php`](../../tests/Unit/Core/Sdk/SdkContractsTest.php)
- [`tests/Unit/Core/SharedSdkDomainTest.php`](../../tests/Unit/Core/SharedSdkDomainTest.php)
- [`tests/Unit/Core/SharedSdkHierarchyTest.php`](../../tests/Unit/Core/SharedSdkHierarchyTest.php)
- [`tests/Unit/Core/SharedSdkOperationsTest.php`](../../tests/Unit/Core/SharedSdkOperationsTest.php)

</details>

<!-- package-reference:end -->
