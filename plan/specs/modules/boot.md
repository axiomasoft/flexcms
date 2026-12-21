# Подключение профилей, Packman и Filament

[Карта модулей](README.md) · [Реальные методы Packman](api/packman-modules.md) · [Панели](api/packman-panels.md) · [Filament](api/packman-filament.md) · [Порядок сборки](../contracts/composition.md) · [T01](../../product-launch/wave1/tasks/T01.md)

Ниже — предлагаемые классы приложения. Пакеты с собственными схемами описывают их у себя. Связывание конкретных реализаций, кода администратора и состава профиля находится в `app/` выбранного корня. Вынос моста в отдельный распространяемый пакет оправдан после появления второго хоста.

## Минимальный граф загрузки

| Место в будущем проекте | Сигнатура и время жизни | Вход, выход и отказ |
|---|---|---|
| `tools/release/ReadWorkspace.php` | `read(string $mapPath): Workspace`, процесс сборки | Прочитать фиксированные пути и SHA, сопоставить подкаталог с package name. Dirty path допустим только в dev с явным отчётом |
| `tools/release/CompileProfile.php` | `handle(ProfileInput $input): ProfileBootPlan` | Из profiles, installed.json, package facts и собранного реестра сформировать детерминированный список providers, модулей, маршрутов, ресурсов, схем и правил. Отказ при недостающем владельце |
| `tools/release/InspectBoot.php` | `handle(ProfileBootPlan $plan, BootCapture $actual): BootDiff` | Нормализовать вызывающие классы и хеш файлов. Приложить к выпуску наблюдение после загрузки на чистом и прогретом кэшах |
| `app/Bridge/Boot/ProfileBootPlan.php` | `fromVerifiedFile(string $path): self`, `providers(): array`, `modules(): array`, `permissions(): array`, `assertProfile(string $profile): void` | Неизменяемые данные выпуска. Путь задаёт boot конкретного выпуска. Данных запроса и выбранного сайта внутри нет |
| `app/Providers/ProfileServiceProvider.php` | `register(): void`, `boot(): void` | Проверить уже загруженную конфигурацию до resolve. Зарегистрировать объявленных поставщиков в порядке плана, зафиксировать повторные вызовы. После регистрации проверить обязательные привязки |
| `app/Bridge/Boot/CheckDiscoveredModules.php` | `compare(ProfileBootPlan $plan, array $manifests): DiscoveryDiff` | Сравнить `ModuleDiscovery::discover()` и скомпилированный `ModuleRegistry::all()`. Лишнее или отсутствующее описание бракует сборку до допуска |
| `app/Bridge/Lifecycle/ProfileActivationPolicy.php` | `check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision` | Запрошенный модуль входит в профиль, допустим для данного account и выполняется разрешённое действие. Содержимого конкретного сайта в контракте нет |
| `app/Providers/PublicationBindings.php` | `register(): void` | Привязать поставщиков блоков, снимков, проверки использования изображения и связей внешних записей. Состав по профилям, без импорта магазина из Content |
| `app/Providers/AdminServiceProvider.php` | `register(): void`, `boot(): void` | Связать панель, допуск, политику видимости и конечный список ресурсов. Проверить разрешения всех включённых классов, запретить дубли путей |
| `app/Bridge/Admin/AdminSurfaceContribution.php` | `items(): array` у модуля | Записи вида key, тип ресурса, route, capability, entity, action. Store передаёт собственный набор только в профиле Store. Связь между ресурсами проходит тот же контроль |

### Сборка и обнаружение

В корневом composer.json каждого из CMS, Store и производного проекта студии явно выключить автоматическое подключение пакетов Laravel. Фрагмент именно **корня** ниже. Он независим от декларации content в пакете.

```json
{"extra":{"laravel":{"dont-discover":["*"]}}}
```

Список `extra.laravel.providers` вложенного пакета используется при компиляции и сверке состава. Все необходимые сторонние поставщики, включая Filament и Livewire, подключаются по явной проверенной карте. Сохранить стандартную загрузку провайдеров самого framework. `config/corex.php`, `config/corex-access.php` и настройки Packman определяются до регистрации любых пакетов и попадают в проверку config cache. Профильный provider подтверждает значения при запуске. P1 обязан провалиться при раннем resolve, повторном discovery или пропущенном провайдере. Собственное обнаружение Packman по installed.json контролируется отдельно. [Документация Laravel 13](https://laravel.com/docs/13.x/packages#opting-out-of-package-discovery), сверено 15.12.2026.

В `corex/packages/media/composer.json` одновременно имеются `extra.laravel.providers` и `extra.packman.module`. Первое — загружаемый поставщик сервисов, второе — объявление модуля. В `corex/packages/media/src/MediaModule.php` проверить пример `ModuleDefinition::manifest(): ModuleManifest`, `WithSchema`, `tablePrefix()` и `schemaSetProviders()`. Для нового модуля с таблицами к этой форме добавляются поставляемые сущности и декларации возможностей. У Render собственных таблиц нет. Включение кода по URL или редакторскому полю не поддерживается.

```json
{
  "name": "flexcms/content",
  "autoload": {"psr-4": {"FlexCMS\\Content\\": "src/"}},
  "extra": {
    "laravel": {"providers": ["FlexCMS\\Content\\ContentServiceProvider"]},
    "packman": {"module": "FlexCMS\\Content\\ContentModule"}
  }
}
```

Это выдержка только о загрузке. Версии, require, prefix и поддержанные фасеты сверять с полной схемой P1. Имя в манифесте должно совпасть с владельцем пакета и реестром выпуска. Разделить форму Authoring и сериализованный результат. Код PHP определяет module и facets, composer указывает класс. Сборка соединяет их с продуктовым профилем. Независимый публичный список capabilities вручную не дублировать.

1. До запуска Laravel проверить dist, полезное дерево и карту Composer. Запретить незаявленные scripts/plugins на сборке. В опубликованном архиве единственный vendor.
2. Выполнить штатное обнаружение модулей из installed.json на разрешённом составе. Сравнить с декларацией. При лишнем пакете остановить сборку. Не фильтровать молча неизвестные manifests. В web не делать повторный обход каталога.
3. Включить CoreX с его транзитивной регистрацией Packman и Schema, затем Access и Media с AzGuard и Vaulter. Учитывать идемпотентность Laravel при повторной регистрации и действия в boot. Записать, какой provider первым извлёк важную зависимость. На compile и обычном request проверить одинаковый список исключений.
4. После всех регистраторов проверить container bindings из [CoreX](corex.md), привязки Sites, MediaPolicy и gate Filament. До выбора сайта не запрашивать текущего пользователя, бизнес-таблицы и grants в singleton. Разрешить provisioning первый запуск без готовой схемы.
5. Сверить план SchemaSet, затем выполняется [отдельный исполнитель](../ddl/classes.md). Любой второй вызов при boot рассматривается как ошибка конфигурации. У декларативного обработчика нет собственного нового DDL в момент покупки.

### Три независимых состояния

| Состояние | Владение и вызов | Как отличить после прерывания |
|---|---|---|
| PHP-код доступен | Профиль, Laravel, Composer. Файл появился только с подписанным выпуском | Однозначный состав по manifest и фактическому дереву, без разрешения конкретному S |
| Модуль активен для account | Публичный `ModuleLifecycle::status(name)`, при необходимости `enable(name,edition,false)` и повторный status плюс `ModuleRegistry::isActive(ctx,name)` | Проверить контекст, реальный gate, версии и DDL. Не использовать uninstall и disable для локальной компенсации покупки |
| Конкретный сайт может использовать версию | Extensions подтверждает право, версию и состояние с учётом срока аренды. Затем отдельная команда Publication | Проверить `ext_site_grants` и активное поколение. У двух сайтов один обработчик, разные разрешения |

В Packman `packages/modules/src/Laravel/RegistryRegistrar.php` использует singletonIf для ModuleActivationGate. `Internal/Gate/TaggedModuleActivationGate` требует согласия всех зарегистрированных участников и отказывает при пустом списке на рассматриваемой ревизии. Встроенное поведение зависит от реально выбранного dist. Включить ProfileActivationPolicy тегом и проверить отсутствие отдельно привязанного обходного gate. Замена прямым binding допустима только при доказанном сохранении всех обязательных политик. Сам gate не решает задачу отзыва доступа уже включённого обработчика.

CoreX `Foundation/Laravel/PackmanRegistrar` оборачивает ModuleLifecycle. В `Foundation/Internal/GuardedModuleLifecycle::enable` переход вызывает штатный путь через план активации. Поэтому нельзя создавать DatabaseModuleLifecycle вручную, держать старый singleton до регистрации CoreX или обходить текущую область через внутренний API. Три проверки — resolve до регистрации хоста, нормальный порядок и повтор из CLI после включения. Провал при первом разрешении устранять порядком запуска, минимальную ошибку реального декоратора предъявлять upstream.

## Панель и видимость

Два разных класса. `App\Bridge\Admin\CmsAdminPanelProvider` наследует `Packman\Panels\Builder\PanelProvider` с `getId(): string` и `panel(PanelBuilder): PanelBuilder`. Описывает правила панели. `App\Providers\Filament\AdminPanelProvider` настраивает фактическую Filament-панель, guard, ресурсы, Livewire и `PackmanFilamentPlugin::make()->guardPanel(...)->enforce()`. Порядок проверяется на пустом проекте с единственным ресурсом. Дополнительный плагин хоста нужен только при выявленном пробеле.

| Путь | Классы и методы | Условие успеха и отказа |
|---|---|---|
| Вход | `PanelAdmitter::admit(Panel, subject, tenant, scopeType, scopeId)` через `CmsPanelAdmissionGate` с `isMember`, `hasRole`, `childScopesWithRole` и `allowsEntry` | Передать явный S, проверить принадлежность, роль и entry. При отсутствии привязки не выбирать первый доступный сайт автоматически |
| Ресурс и список | `CmsFilamentSurfaceGate::authorizeResource` и `scopeVisibleQuery` | Пересечение S и ScopeResolver до подсчётов. Экспорт и поиск проходят равноценный фильтр или закрыты |
| Страница и виджет | `authorizePage`, `authorizeWidget` | Заголовок, счётчик, badge, widget и маршрут прямого перехода дают один допуск. Не передавать скрытые данные в Livewire state |
| Вложенные модели | `authorizeRelationManager` и `resolveRelationAbility` | Проверить родителя, связь и запись отдельно. Неизвестная связь закрыта, в том числе при ручном запросе |
| Общие перехватчики | `beforeGate`, `canExport` | Передача неизвестного решения следующей проверке не означает разрешение. Собственные защищённые функции без mapping закрыты. Экспорт MVP выключен |
| Livewire и команды | Владелец операции снова вызывает `Authorize::handle` с текущим S, Viewer и целевым объектом | После изменения роли повтор команды отклонён, даже если исходный экран содержал кнопку |

Полные аргументы см. [FilamentSurfaceGate](api/packman-filament.md). До собственной реализации проверить `DefaultFilamentSurfaceGate` из штатного binding и реальные hooks `FilamentSecurityRegistrar`. При полном совпадении поведения оставить базовый адаптер и делегаты политик хоста. Отказ по неизвестному mapping закрепляется независимо от варианта. Нельзя рекурсивно возвращать проверку beforeGate в саму себя вызовом Gate по той же ability.

**Минимальный опыт.** Один редактор, один узел на s1, одноимённый узел s2, один разрешённый ресурс и один неизвестный. Проверить меню, прямой URL, список, изменение, действие после отзыва, видимость виджета, повторное подключение Livewire и очередь с просроченной областью. Результат связывается с настоящими методами. Тест должен показать причину отказа и отсутствие записи.
