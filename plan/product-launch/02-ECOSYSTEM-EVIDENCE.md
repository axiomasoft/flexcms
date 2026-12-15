# Что уже лежит в экосистеме

> Архив этапа 1. Статусы и гипотезы ниже относятся к первому срезу. Рабочая редакция — [синтез этапа 2](synthesis/README.md), [свежие ревизии](synthesis/revisions.md) и [границы W1](specs/README.md).

Срез 15.12.2026. Корень для локальных путей — `~/projects/`, кроме явно названного Brain. Прочитаны манифесты, выбранные реализации, тесты и документы. Это статическая сверка. Наличие класса, сценария или версии в lock-файле ещё не подтверждает совместный запуск. В FlexCMS на старте нет исходников. Отдельного соседнего каталога FlexStore в этом рабочем пространстве нет.

## Три источника версий

| Репозиторий | Локальный HEAD | GitHub main на момент сверки | Что следует из сравнения |
|---|---|---|---|
| corex | `5d20d183` | [84374d24](https://github.com/axiomasoft/corex/tree/84374d24600ddf9b76261a249f479024417a67a2) | Совпали по хешу корневые README, composer.json, packman.json, манифест ядра и flex/crm, docs/dev-doctrine, docs/architecture/ecosystem-dependencies и README operations, media, custom-fields, tenancy |
| flexcrm | `3434f945` | [3434f945](https://github.com/axiomasoft/flexcrm/tree/3434f94586ace857f7edddb5c6abd2ba54fd4470) | В рабочем дереве есть изменения, в т.ч. tenant-migrations. Приложения и корневой проект проверены по отдельности |
| packman | `8c6c7a8` | [87c028a1](https://github.com/axiomasoft/packman/tree/87c028a1e462b9c2aa41159a119f53264547c950) | Совпали ModuleManifest, ModuleActivationGate, PackmanMigration и манифест filament |
| azguard | `60160d06` | `6afbf297` | Совпали манифесты core и filament |
| tenant | `565af8b` | `565af8b6` | Сверена ревизия. Привязка CoreX указывает на другой снимок |
| vaulter | `e6d61e3a1` | `c773cd10` | Совпали манифесты core и media |
| chatom | `cf8a5a5f` | `cf8a5a5f` | Много локальных изменений. Проверять контракт выбранного выпуска |
| themeon → themeply | `dbb1817` | `84ea87b7` | Совпали манифесты core и vite, это пакеты npm |
| commerz | `ac7044d` | [949a8bd7](https://github.com/axiomasoft/commerz/tree/949a8bd7e8e561fb13c15ef90a65c52df29b1f7a) | Совпали PlaceOrder, CommerceContext и манифест full. Локально изменён служебный файл |
| aifina | `0818e00f` | `274ae17d` | Совпали фасад лицензирования и индекс исследований |
| erp-sdk | `7eefb9e` | [77fccec8](https://github.com/axiomasoft/erp-sdk/tree/77fccec83304ab4d82e4973383af726c9443e184) | В локальном дереве Dart нет ожидаемого каталога crates. Rust-код и схему лицензии сверял отдельно на GitHub |
| pubhub, tariffler | `b516de6`, `6cedbc6` | `b516de67`, `6cedbc6c` | У PubHub план, у Tariffler есть PHP-пакеты |

Третий источник — состав конкретной установки. В `packages/corex/composer.lock` Laravel `13.44.1`, Packman `0.1.2@d4eaf2ad`, Tenant `6325c62d`, AzGuard `42bdb639`, Vaulter `b230f6e2`. В корневом `composer.json` есть inline-описания `type: package` с путями PSR-4 до вложенных пакетов. В `packages/packman/composer.lock` для разработки разрешены Laravel `13.46.0`, Filament `5.12.6`, Livewire `4.4.12`. В `packages/vaulter/composer.lock` Packman `0.1.1`. Это разные сборки. Нельзя составить из этих номеров готовый lock FlexCMS. DR-04 должен предложить общую проверенную матрицу и способ её повторить.

## Два разных FlexCRM

- `packages/corex/products/flex-crm/composer.json` — библиотека `flex/crm` на `axiomasoft/corex ^2.0@dev`, Packman и Laravel 13. README и `resources/contracts/php-api.json` задают поведение сделок, лидов и контекста. Это доступный пример потребителя. Его присутствие в корневом `require` монорепозитория отличается от зависимостей `packages/core/composer.json`.
- `flexcrm/composer.json` — окружение инструментов. Конфликты с `laravel/framework` и `axiomasoft/corex`. Все шесть `apps/{central,crm,files,messenger,feed,ai}/composer.json` требуют PHP `^8.6`, Laravel `^13.44`, отключают автообнаружение провайдеров и явно конфликтуют с CoreX. В шести lock-файлах Laravel `13.45.0`. В `architecture/manifests/private-packages.json` запрещены CoreX и corex-tools для приложений.
- `flexcrm/packages/{kernel,runtime,wire,outbox,sdk,testing}` — собственные общие средства. `kernel` требует PHP `^8.6` и Illuminate Database, `runtime` отвечает за загрузку и контекст очереди. В `sdk/src/ModuleManifest.php` регистрируются владелец, схемы, операции, разрешения, события и позиции интерфейса. SDK зависит от kernel, в его манифесте лицензия proprietary. Вынос кода потребует проверки зависимостей и прав.
- `flexcrm/architecture/manifests/{data-ownership,tenant-migrations,modules,private-packages}.json`, `architecture/schemas`, `contracts`, `tools/bin/{ctx,impact,contract-compat,manifest-compile,gate,naming-lint}` — материал для автоматической проверки границ. Правило S21 в `AGENTS.md` запрещает автоматическую загрузку миграций поставщика. Тот же риск нужно решить в CMS при участии Packman.
- `modules/crm/Commerce/src/Presentation/Manifest/CommerceModuleManifest.php` объявляет схему `commerce`, операции и обработчики. `Application/Queries/ResolveProductPriceQuery.php` показывает вход/выход, атрибуты операции, права и каналы. `Infrastructure/Commerz/` содержит пять адаптеров — Catalog, Pricing, Stock, OrderBilling, Subscription. `CommerzCatalogAdapter.php` допускает необязательный драйвер, чтение таблиц `commerce.cmz_*` и классификацию части ошибок по тексту. В самостоятельном Commerz базовая ошибка лежит в `Commerz\Errors`. Для нового API проверять настоящую сигнатуру и стабильный код ошибки. Отсюда нельзя заключить, что интеграция сломана или готова к переносу.
- `apps/crm` требует в том числе Commerz B2B, sales, catalog и subscriptions. `apps/central` отдельно требует core, pricing, promotions и sales и конфликтует с subscriptions. Перенос торговли в опцию требует инвентаризации обоих потребителей, их таблиц, событий, планировщика и сценария открытия исторической сделки.
- `frontend/package.json` фиксирует Nuxt `4.7.1`, Vue `3.6.0-rc.19`, Naive UI `2.45.3`, локальные архивы Themeply `0.0.0` и скрипт синхронизации. Полезно для проверки общей темы и соглашений TypeScript. Версию RC предстоит оценивать отдельно.

## CoreX по пакетам

Локальные пути в этой таблице отсчитываются от `packages/corex/packages/`. Перечислены все 22 каталога. Профиль первой волны предположительный.

| Пакет или группа | Что найдено и что взять | Проверка или причина отложить |
|---|---|---|
| `core` | `Context/Data/TenantContext.php` даёт account, workspace и boxed. `Context/Internal/SingleAccountResolver.php` задаёт постоянный аккаунт. `Data/Data/DataScope.php` v3 включает deployment, binding, generation, incarnation, restoreEpoch и principal | Постоянный ID не годится для идентификации инсталляций. Добавить уровень сайта в продукте. Разобрать необходимость Departments, аудита, настроек и Messaging в минимальном ядре |
| `access`, `panels`, `tenancy` | AccessChecker и ScopeResolver, проекция контекста в Packman, `Runtime/Internal/TenantRuntimeManager.php` поверх Tenant | Сравнить простую коробку и управляемую организацию. Не поднимать полный жизненный цикл аккаунтов ради одной страницы |
| `operations` | `core/src/Invocation/Contracts/{OperationHandler,RequestContext}.php` и `operations/src/Invocation/Laravel/AuthenticatedOperationContext.php`. Явное подключение провайдера, версии API, OpenAPI, idempotency, bulk | Для анонимного чтения нужен выбор. Текущий путь требует principal и client. Сверить правила Laravel со схемой JSON и проекцией полей |
| `custom-fields` | `Values/Contracts/FieldValues.php`, `Values/Internal/JsonbFieldValues.php`. Версии, стабильные ID, типы, права, обработка смены схемы | Не подменять физические таблицы JSONB. Выделить повторно используемые типы и проверки |
| `media` | `Files/Contracts/MediaLibrary.php`, MediaAttachments, MediaPolicy. Хранение через Vaulter, приватные ссылки | Требуется явная публикация разрешённой производной и отзыв. Путь до CDN в коробке не дан |
| `intl` | Локаль, деньги, курсы | Сопоставить типы с денежными объектами Commerz. Хозяин итогов продажи один |
| `search`, `search-custom-fields`, `search-intl`, `search-meilisearch` | Повторная проверка кандидатов, мосты для полей, языков и отдельного движка | Первая витрина обходится простым запросом. Поиск не должен выдавать снятую публикацию |
| `import-export`, `webhooks` | `Contracts/TransferRunner.php`, подписки и повтор отправки | Вторая волна для переноса сайта и обмена с CRM. Стабильный ID предметного события хранить отдельно от попытки доставки |
| `notifications`, `scheduler`, `workflow` | Уведомления, отложенная работа и исполнение процесса | Включать только при доказанном сценарии. Публикация вручную не требует полноценного движка процессов |
| `recurrence`, `recurring-tasks`, `tasks`, `tasks-workflow`, `tools` | Расписание, задачи, связь с процессами и инструменты для операций | Примеры независимых возможностей и связующих пакетов. В коробку по умолчанию не входят |

Полезные опоры — `docs/dev-doctrine.md`, `docs/architecture/{schema-policy,table-ownership,ecosystem-dependencies}.md`, `scripts/package-graph-gate.json` и `tests/Arch/{PackageGraphTest,ApiContractCompatibilityTest,MigrationToolingGuardTest}.php`. Ядро требует PHP `^8.4`, Laravel `^13.0`, Packman, schema и modules. В `packman.json` задан диапазон PHP `>=8.4 <8.6`. Общая матрица с CRM требует отдельного решения даже при формально широком ограничении Composer.

## Семь владельцев за пределами CoreX

Пути далее относительно `~/projects/packages`. Общее для кандидатов в `extra/vendors` — удобный способ получить конкретную версию. Зависимости и условия запуска различаются.

| Владелец | Реальная точка стыка | Рабочая граница |
|---|---|---|
| `packman` | `packages/modules/src/Contracts/{Definition/ModuleDefinition,Lifecycle/ModuleLifecycle,Lifecycle/ModuleActivationGate}.php`, `Data/Lifecycle/ModuleManifest.php`, `packages/schema/src/{Laravel/PackmanMigration,Contracts/Migration/SchemaMigrator}.php` | Ядро, modules, schema, plugins, panels, filament, devtools, testkit. Декларация модуля и локальное состояние отделены от каталога покупок. Префикс манифеста принимает 2–3 строчные латинские буквы. `disable` сохраняет данные. Удаление и очистка отдельны |
| `azguard` | `packages/core/src/{Authorization,Permissions,Roles,Panels}`, `packages/filament/src/AzGuardPlugin.php`, audit и scopes | Проверка права операции, строки и панели. Проверить общий путь с CoreX Access и `PackmanFilamentPlugin`. Дублированный каталог ролей опасен |
| `tenant` | `packages/core/src/Contracts/Runtime/TenantRuntime.php` с current, enter, run и restore. Отдельные laravel, panels, postgres | Изоляция запроса и воркера. Сайты, домены, магазин и продавец имеют собственные идентификаторы |
| `vaulter` | `packages/media/src/Contracts/Cas/{BlobStore,BlobPins}.php`, core, media, drive, documents, azguard, filament, vue, webhooks и комплект vaulter | Содержимое и удержание файла. Открытая картинка, текст alt и разрешение на публикацию принадлежат сайту. Drive и офисная часть не обязательны |
| `chatom` | `packages/core/src/{Actors,Spaces,Messages,Outbox,Operations,Http}`, attachments, forum, poll, voice-message, webhooks, testkit | Пример PHP + REST + повторяемая запись. Чат заказа возможен после проверки прав покупателя. Общий outbox ядра остаётся отдельной задачей |
| `themeon` | `packages/{core,css,colors,vite,tailwind,vue,nuxt,naive,cli}`, имя `@themeply/*`, в `vite/package.json` Node `>=22.12.0` | Компилирует токены и CSS. Смена шаблона, схема блока и приоритет тем остаются в CMS. Проверить поставку готовых ресурсов без Node у клиента |
| `commerz` | `packages/core/src/Context/CommerceContext.php`, `packages/sales/src/Checkout/{Data/PlaceOrder,Internal/OrderPlacement}.php`, `tests/EndToEnd/{ShopScenarioTest,CrmMixedHostTest,CrmScenarioTest}.php` | Самостоятельная торговля. Проверить core, catalog, pricing, inventory и sales, необходимость shipping и promotions. `full` также требует b2b, subscriptions и stored-value. Testkit отдельно. Полная сборка полезна как контроль |

### Три стыка, которые нужно проверить на исполняемом примере

1. **Гость в API.** В `corex/packages/operations/src/Invocation/Laravel/AuthenticatedOperationContext.php` нет допуска при пустом principal или отсутствии атрибута `corex.client_id`. В `Authorization/Internal/DenyPrincipalResolver.php` возвращается null. Сравнить отдельную гостевую проекцию и явно определяемого хостом гостя с минимальными правами. Тест должен включать и закрытую операцию с отказом. DR-06, 14.
2. **Платная активация.** Комментарий к `ModuleActivationGate` упоминает разрешающий вариант для коробки. В `packman/packages/modules/src/Laravel/RegistryRegistrar.php` используется `singletonIf` с `TaggedModuleActivationGate`. Его `check` при отсутствии настроенной политики возвращает `activation_gate_unconfigured`. Проверить реально выбранное связывание, отсутствие права, повтор и судьбу активного модуля при недоступности каталога. Активация установки начинается раньше загрузки Packman. DR-21–23.
3. **Самовывоз.** В `commerz/packages/catalog/src/ProductTypes/Internal/Kinds/PhysicalKind.php` метод `requiresShipping()` возвращает true. В `sales/tests/Feature/Carts/SplitDeliveryAndPickupCartTest.php` есть котировка с выбранной точкой и пустым shippingAddress. В `sales/src/Checkout/Internal/OrderPlacement.php` при физической позиции проверяется shippingAddress, отдельно проверяется delivery при включённом requireDelivery. Сравнить до конца `PickupPoint` и `LocalPickup` с адресом точки без домашнего адреса покупателя. В `shipping/src/PickupPoints/Contracts/PickupPoints.php` уже есть поиск и проверка выбора. Наличие котировки не доказывает размещение заказа. Нужен прогон на выбранном выпуске до решения о смене Commerz. DR-17–18.

## Лицензии, портал и остальной периметр

- `aifina/plan/product-launch/` — использованы 01-MASTER-PLAN-TWO-WAVES, deep-research/INDEX, пример 03, ADR-PL-01 и структура wave1/wave2. Методика — `aifina/plan/DEEP-RESEARCH-PROMPT-GUIDELINE.md`. `aifina/crates/aifina-licensing/src/lib.rs` переэкспортирует Rust-библиотеку, `aifina-store-pg/src/licensing/state/admission.rs` показывает применение по операции. Указанный в Cargo путь в локальном erp-sdk отсутствует. На закреплённой ревизии проверены [кодек](https://github.com/axiomasoft/erp-sdk/blob/77fccec83304ab4d82e4973383af726c9443e184/crates/axioma-licensing/src/envelope_codec.rs) и [схема v1](https://github.com/axiomasoft/erp-sdk/blob/77fccec83304ab4d82e4973383af726c9443e184/crates/axioma-licensing/schemas/axioma-entitlement-envelope.v1.schema.json). Подписывается канонический payload, проверяются версия и последовательность. Обязательные части planeAInstance, planeBRegcontent и planeCTariffler и закрытая схема ограничивают прямой перенос в CMS.
- `pubhub/plan/{README,01-platform-and-hosts,02-publication-and-operations,03-delivery}.md` предлагает общий каталог и выдачу для установки. Есть кандидат для FlexCMS — редакционный блок. Исторический RegHub, план PubHub и реальная готовность сервиса требуют сверки. Готовый удалённый сервис для волны 1 не предполагается.
- `tariffler/packages/{core,quotas,sponsorship,testkit}` — доступ и квоты. `billium` (`a3910f4`) и `billium-rust` (`c2e7f25`) — кандидаты для обязательств платформы, не включаем бухгалтерию в сайт. `billium-reconcile` — соседнее дерево, не отдельная обязательная зависимость. Проверять условия распространения по конкретному файлу и выпуску.
- Остальные соседние каталоги отсортированы по назначению из README. `vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets` — дополнения для документов. `sockit` — социальные возможности. `agenthub`, `agentools`, `botkit`, `controllm`, `knowkit`, `loqum` — агенты, инструменты, чаты, языковые модели, поиск по документам и голос. `proxyma` и `browsehub` — сетевые маршруты и автоматизация браузера. `swissknifeman` и `perplexity-web-mcp` относятся к инструментам разработки. Для них нет обязательного сценария первой волны. Это инвентаризация назначения, без аудита реализаций.
- Исторические предложения в `~/Vaults/Brain/recommendation/{FlexCMS,FlexStore,CoreX,RegHub}.md` имеют статус proposed. Сохраняем кандидат DiaBox для проверки нестандартного варианта товара, перенос схемы студией, раздельную доставку формы и создание лида, две скорости обмена с 1С. В `diabox/README.md` сейчас описаны модели Blender. Выбор первого клиента остаётся за владельцем. Предыдущие варианты бесплатной CMS, схемы сначала в runtime и отдельной платформы Store уступают текущему брифу по активации, миграциям и мини-магазину.

## Проверка перед архитектурным решением

Снять заново HEAD и локальные изменения, составить таблицу фактических lock-версий приложений и входных манифестов. Затем на изолированной установке проверить загрузку провайдеров, миграции, активацию, публичный запрос, один заказ, повтор и отключение модуля. При противоречии между README, комментарием контракта и поведением сохранить минимальный тест и сослаться на конкретные ревизии всех участников.
