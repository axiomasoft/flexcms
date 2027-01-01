# Ядро и состав приложения

[К списку задач](README.md) · [Архитектура](../architecture/OVERVIEW.md)

## 2. Проследить загрузку ядра

Если сервис недоступен, выполните `scripts/run-qa.sh exec php artisan flex:introspect --json`. Начните со списков `modules`, `routes` и `mcp`. Затем проверьте, установлен ли пакет, выбран ли его провайдер и доступен ли модуль в текущей области.

1. [Точка входа](../../bootstrap/providers.php) вызывает `Compositions::providersForBootstrap()`. [Манифест](../../edition.json) задаёт издание и включённые возможности. [Compositions](../../app/Composition/Compositions.php) объединяет обязательные провайдеры с выбранными, убирает дубли и подключает интеграции.
2. [ModuleInventory](../../core/foundation/src/Modules/Discovery/ModuleInventory.php) собирает определения из метаданных Composer, локальных пакетов и встроенных расширений. [ModuleDiscoverer](../../core/foundation/src/Modules/Discovery/ModuleDiscoverer.php) извлекает декларации. [ModuleCompiler](../../core/foundation/src/Modules/Compiler/ModuleCompiler.php) собирает проверенный реестр.
3. [ModuleCompositionPolicy](../../core/foundation/src/Modules/ModuleCompositionPolicy.php) считает модули `Core` и `Official` постоянно активными. Для расширений проверьте состояние в [PackmanModuleStateStore](../../core/foundation/src/Modules/Lifecycle/PackmanModuleStateStore.php) в нужной области. Список провайдеров сам по себе не подтверждает доступ к операции.

При выборе места для кода оставляйте универсальные контракты в `core/`, правила публикации и редактора в `packages/`, сборку приложения в `app/`, проектные описания в `studio/`. Проверьте направление зависимостей [архитектурным тестом](../../tests/Arch/PackageDependencyArchTest.php).

## 3. Добавить пакет

Возьмите за образец [манифест Forms](../../packages/forms/composer.json). Для нового CMS-пакета, например `flexcms/faq`, выполните следующие шаги.

1. Создайте `packages/faq/composer.json`. Задайте `name`, версию PHP, прямые зависимости и PSR-4 для `Flex\Faq\` в `src/`. Если пакет содержит блоки, добавьте отдельное соответствие для `blocks/`. Объявите `extra.flexcms.layer` со значением `cms`, `extra.flexcms.kind` со значением `module`, класс в `extra.packman.module` и провайдер в `extra.laravel.providers`.
2. Создайте классы из следующего раздела. Публичные порты храните в `src/Contracts/`, DTO в `src/Data/`, внутреннюю реализацию в `src/Internal/`. Шаблоны панели размещайте в `resources/views/`. Тесты добавляйте в корневой `tests/`.
3. В [корневом манифесте](../../composer.json) добавьте версию пакета в `repositories` для `packages/*` и требование в `require`. Обновите только нужные зависимости, например `scripts/run-qa.sh exec composer update flexcms/faq --no-scripts`. Проверьте изменения `composer.lock`. Для включения пакета в поставку обновите также выбранные [издания](deployment.md) и их состав.
4. Запустите `scripts/run-qa.sh exec composer deps` и `scripts/run-qa.sh exec composer test:arch`. [PackageAnatomyArchTest](../../tests/Arch/PackageAnatomyArchTest.php) проверяет доступность классов модуля и провайдера, [DeclaredDependencyArchTest](../../tests/Arch/DeclaredDependencyArchTest.php) выявляет пропущенные зависимости.

## 4. Объявить модуль

1. Создайте наследника `ModuleDefinition` по примеру [FormsModule](../../packages/forms/src/FormsModule.php). Верните из `manifest()` объект `ModuleManifest::make(self::PACKAGE)` с тем же именем, что в Composer. Для владельца таблиц закрепите уникальный префикс через `tablePrefix()` и объявите [набор миграций](data.md).
2. Реализуйте только нужные интерфейсы. `WithPermissions` объявляет права, `WithOperations` возвращает классы операций, `WithEvents` задаёт события и подписчиков, `WithPanelContributions` расширяет существующую панель. Реестр собирается без SQL. Храните в нём скалярные значения, имена классов и массивы без замыканий.
3. По примеру [FormsServiceProvider](../../packages/forms/src/FormsServiceProvider.php) зарегистрируйте зависимости в `register()`. Объекты, зависящие от запроса или задания, связывайте через `scoped()`. В `boot()` подключайте шаблоны и маршруты с контроллерами. В [Compositions](../../app/Composition/Compositions.php) включите модуль и провайдер в выбранное издание. Автоматическое обнаружение Laravel в корне отключено.
4. В рабочей копии пересоберите оба реестра и кеш маршрутов. [ModuleCompilationOfflineTest](../../tests/Feature/Modules/ModuleCompilationOfflineTest.php) фиксирует требования к автономной сборке, [ConflictDetectorTest](../../tests/Feature/Modules/ConflictDetectorTest.php) проверяет конфликты.

```sh
scripts/run-qa.sh exec php artisan modules:compile
scripts/run-qa.sh exec php artisan flex:modules:compile
scripts/run-qa.sh exec php artisan route:cache
scripts/run-qa.sh pg tests/Feature/Modules/AssembledModuleStateTest.php
```

Проверьте `closures=0` в выводе компилятора Flex и совпадение имён в обоих реестрах. После смены кешей перезапустите долгоживущие процессы.

## 5. Ввести типизированную настройку

Для примера проследите путь `themes_path` от переменной окружения до компиляции блоков.

1. Задайте внешний ключ и значение по умолчанию в [конфигурации пакета](../../packages/render/config/flex-render.php). Вызовы `env()` остаются в файлах конфигурации.
2. Добавьте типизированное поле в объект параметров по образцу [RenderOptions](../../packages/render/src/Data/RenderOptions.php). В [RenderConfigSection](../../packages/render/src/Config/RenderConfigSection.php) метод `key()` выбирает раздел, `settingsClass()` задаёт тип результата, `compile()` читает поля через `ConfigReader`. Для некорректного значения вызовите `$config->fail()` с именем поля и безопасным пояснением.
3. Подключите значения по умолчанию и зарегистрируйте секцию один раз в [провайдере](../../packages/render/src/RenderServiceProvider.php). В потребитель внедряйте объект параметров. Для изменяемых редактором настроек с наследованием и секретами используйте отдельную [схему настроек модуля](../architecture/CONFIGURATION-AND-COMPOSITION.md).
4. Добавьте тесты для значения по умолчанию, переопределения, неизвестного ключа и неверного типа в духе [CmsConfigurationTest](../../tests/Unit/Content/CmsConfigurationTest.php). Пересоберите кеш в целевом издании и проверьте все секции.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Content/CmsConfigurationTest.php
scripts/run-qa.sh exec php artisan config:cache
scripts/run-qa.sh exec php artisan packman:config:validate
```

## 15. Подключить опциональную интеграцию

Рассмотрим индексирование опубликованных страниц. Владельцем содержимого остаётся Publication, поисковый пакет принимает общий тип документа.

1. Поместите адаптер в `app/Composition/`. [PublishedPageSearch](../../app/Composition/Search/PublishedPageSearch.php) получает проекцию активного релиза и переносит в `ScopedSearchDocument` идентификатор, область, локаль и видимость. Берите эти поля из проверенной проекции отдельно от редактируемого содержимого.
2. Зарегистрируйте адаптер в [отдельном провайдере](../../app/Composition/Search/PublishedSearchServiceProvider.php). Добавляйте его в `Compositions::providersFor()`, только когда подключены обе стороны. Выберите место запуска индексации отдельно от регистрации сервиса.
3. Проверьте три состава приложения по [EditionCompositionBindingsTest](../../tests/Feature/Core/EditionCompositionBindingsTest.php). Для Search без CMS и CMS без Search адаптер должен отсутствовать. При включении обеих сторон проверьте доступность адаптера и границы сайта.

## 24. Объявить capability издания

1. Добавьте вариант в [Capability](../../app/Composition/Capability.php), ограничьте допустимые издания в `availableFor()` и сопоставьте провайдеры в `Compositions::optional()`. Проверьте формируемое имя пакета `flexcms/<значение>`. Если модуль уже обязателен для конкретного издания, исключите это издание из списка опциональных.
2. Обеспечьте наличие пакетов в целевой сборке. `optionalCapabilities` описывает доступные варианты. Чтобы подключить установленные провайдеры, добавьте имя в `enabledCapabilities` до загрузки приложения. Пример рабочего дерева — `{"edition":"cms","enabledCapabilities":["runtime","chat"]}`. Новый состав выпускайте новой сборкой.
3. Проверьте [чтение манифеста](../../app/Composition/EditionManifest.php) и отказы при дублях, неизвестном имени и отсутствующем провайдере. Для публикации возможностей API отдельно задайте `OperationSchema::capabilities` в [контракте операции](operations.md).

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Core/EditionManifestTest.php
scripts/run-qa.sh pg tests/Feature/Core/EditionCompositionBindingsTest.php
```
