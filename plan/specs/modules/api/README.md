# Путеводитель по исходным API

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

[Как применять в FlexCMS](../README.md) · [Подключение CoreX](../corex-scope.md)

| Пакет Composer | Прямые требования семейства | Провайдеры в extra.laravel | Карта |
|---|---|---|---|
| `axiomasoft/corex` | `packman ^0.1`, `packman-schema ^0.1`, `packman-modules ^0.1.1` | `CoreX\CoreServiceProvider` | [125 типов](corex-core.md) |
| `axiomasoft/corex-access` | `corex ^2.0@dev`, `azguard ^2.0@dev`, `packman ^0.1`, `packman-modules ^0.1.1`, `packman-schema ^0.1.1` | `CoreX\Access\AccessServiceProvider` | [15 типов](corex-access.md) |
| `axiomasoft/corex-media` | `corex ^2.0@dev`, `packman ^0.1`, `packman-modules ^0.1.1`, `packman-schema ^0.1`, `vaulter-core ^1.0@dev`, `vaulter-media ^1.0@dev` | `CoreX\Media\MediaServiceProvider` | [11 типов](corex-media.md) |
| `axiomasoft/corex-operations` | `corex ^2.0@dev`, `packman ^0.1`, `packman-modules ^0.1.1`, `packman-schema ^0.1` |  | [89 типов](corex-operations.md) |
| `axiomasoft/corex-panels` | `corex ^2.0@dev`, `packman ^0.1`, `packman-panels ^0.1` | `CoreX\Panels\PanelsServiceProvider` | [3 типов](corex-panels.md) |
| `axiomasoft/packman` |  | `Packman\PackmanServiceProvider` | [61 типов](packman-core.md) |
| `axiomasoft/packman-modules` | `packman ^0.1`, `packman-schema ^0.1` | `Packman\Modules\ModulesServiceProvider` | [56 типов](packman-modules.md) |
| `axiomasoft/packman-schema` | `packman ^0.1` | `Packman\Schema\Laravel\SchemaServiceProvider` | [20 типов](packman-schema.md) |
| `axiomasoft/packman-plugins` | `packman ^0.1.1` | `Packman\Plugins\Laravel\PluginsServiceProvider` | [12 типов](packman-plugins.md) |
| `axiomasoft/packman-panels` | `packman ^0.1`, `packman-schema ^0.1` | `Packman\Panels\Laravel\PanelsServiceProvider` | [21 типов](packman-panels.md) |
| `axiomasoft/packman-filament` | `packman ^0.1`, `packman-panels ^0.1` | `Packman\Filament\PackmanFilamentServiceProvider` | [5 типов](packman-filament.md) |
| `axiomasoft/azguard` | `packman ^0.1`, `packman-panels ^0.1`, `packman-plugins ^0.1.1`, `packman-schema ^0.1` | `AzGuard\AzGuardServiceProvider` | [97 типов](azguard-core.md) |
| `axiomasoft/vaulter-core` | `packman ^0.1`, `packman-plugins ^0.1.1`, `packman-schema ^0.1` | `Vaulter\VaulterServiceProvider` | [47 типов](vaulter-core.md) |
| `axiomasoft/vaulter-media` | `packman ^0.1`, `packman-plugins ^0.1`, `packman-schema ^0.1`, `vaulter-core self.version` | `Vaulter\Media\VaulterMediaServiceProvider` | [19 типов](vaulter-media.md) |
| `axiomasoft/commerz` | `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\CommerzServiceProvider` | [52 типов](commerz-core.md) |
| `axiomasoft/commerz-catalog` | `commerz ^0.1`, `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\Catalog\CatalogServiceProvider` | [22 типов](commerz-catalog.md) |
| `axiomasoft/commerz-pricing` | `commerz ^0.1`, `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\Pricing\PricingServiceProvider` | [11 типов](commerz-pricing.md) |
| `axiomasoft/commerz-inventory` | `commerz ^0.1`, `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\Inventory\InventoryServiceProvider` | [14 типов](commerz-inventory.md) |
| `axiomasoft/commerz-shipping` | `commerz ^0.1`, `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\Shipping\ShippingServiceProvider` | [14 типов](commerz-shipping.md) |
| `axiomasoft/commerz-sales` | `commerz ^0.1`, `packman ^0.1.2`, `packman-panels ^0.1.2`, `packman-plugins ^0.1.2`, `packman-schema ^0.1.2` | `Commerz\Sales\SalesServiceProvider` | [25 типов](commerz-sales.md) |

Всего в выборке 719 типов и 2168 объявлений публичных методов. Включены контракты, SPI, точки регистрации и несколько внутренних реализаций, влияющих на запуск. Ссылки на operations и panels CoreX служат сравнению в P1. Состав выпуска задаёт [C1](../../../product-launch/wave1/specs/C1.md). Без проверки назначения SPI пользоваться типом как расширением нельзя.
