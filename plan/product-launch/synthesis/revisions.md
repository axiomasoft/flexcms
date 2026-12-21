# Версии для принятия решений

**Повторная сверка 15.12.2026 в 14:56 МСК.** Все 14 удалённых main соответствуют приведённым ниже копиям исходников. Локальный aiFINA теперь на `49fd6381d3`, как и удалённый. В таблице оставлен первоначальный локальный срез. Структура вех и каталогов доработана с учётом этого плана. Новый SHA уже был учтён в сравнении удалённых исходников, вывод о лицензировании не изменился.

15.12.2026 MSK · Срез 2, база сравнения [02](../02-ECOSYSTEM-EVIDENCE.md). Исходники прочитаны статически. Удалённая колонка — отдельные shallow-клоны GitHub axiomasoft, ветка по умолчанию, ссылки фиксируют полный SHA. Для сравнения с потребителями в эти копии загружены и их коммиты. В рабочих деревьях соседей только чтение. Число после локального SHA — строки git status --porcelain, включая незарегистрированные пути. Прочерк означает отсутствие дерева, файла или ограничения. Профиль — корневые composer.json / packman.json удалённой ветки. Последняя колонка — commit из flexcrm/architecture/manifests/private-packages.json, для erp-sdk из aifina/Cargo.toml, затем число отличающихся файлов от этого commit до удалённой вершины (весь репозиторий). Это сравнение деревьев, не утверждение о совместимости.

| Репозиторий | Локальный HEAD · изменения | Удалённый HEAD · дата коммита | PHP Composer / Packman | Привязка потребителя · Δ |
|---|---|---|---|---|
| corex | `84374d2460` · 0 | [84374d2460](https://github.com/axiomasoft/corex/tree/84374d24600ddf9b76261a249f479024417a67a2) · 2026-11-27 | `^8.4` / `>=8.4 <8.6` | [84374d2460](https://github.com/axiomasoft/corex/tree/84374d24600ddf9b76261a249f479024417a67a2) · 0 |
| packman | `a0bd0ff40d` · 0 | [87c028a1e4](https://github.com/axiomasoft/packman/tree/87c028a1e462b9c2aa41159a119f53264547c950) · 2026-12-15 | `>=8.4 <8.7` / `>=8.4 <8.7` | [7e53f85475](https://github.com/axiomasoft/packman/tree/7e53f854751a6bf778c2dc38e38fc369a7e86463) · 81 |
| tenant | `3a9f2cff79` · 0 | [565af8b6ec](https://github.com/axiomasoft/tenant/tree/565af8b6ec2c90f618506b5ad9aac2ca81d0a551) · 2026-12-12 | `>=8.4 <8.7` / `>=8.4 <8.7` | [d68d86d134](https://github.com/axiomasoft/tenant/tree/d68d86d1343d2b8d0f27d059c1e6525c8be3a520) · 16 |
| azguard | `72c7174ed2` · 0 | [6afbf29735](https://github.com/axiomasoft/azguard/tree/6afbf29735a2c423dd8a7d8617a47eca73460352) · 2026-12-13 | `>=8.4 <8.7` / `>=8.4 <8.7` | [9b03ad132e](https://github.com/axiomasoft/azguard/tree/9b03ad132ea60d6adb7565ac11d99a0f59c9e8aa) · 26 |
| vaulter | `30ebf5d013` · 0 | [c773cd10b0](https://github.com/axiomasoft/vaulter/tree/c773cd10b03888b5bfb1a1b7dca3353f79e9dab7) · 2026-12-12 | `>=8.4 <8.7` / `>=8.4 <8.7` | [30ebf5d013](https://github.com/axiomasoft/vaulter/tree/30ebf5d0136a37c67370ef82365c60464c095d72) · 195 |
| chatom | `d8a319c3b8` · 0 | [8904fad057](https://github.com/axiomasoft/chatom/tree/8904fad0576a2a1224b6b579cbef78520d5fa389) · 2026-12-15 | `>=8.4 <8.7` / `>=8.4 <8.7` | [c44012aca0](https://github.com/axiomasoft/chatom/tree/c44012aca009ff7dfcdedf52fa3424204dcfba71) · 708 |
| themeon | — | [372e439983](https://github.com/axiomasoft/themeon/tree/372e439983ee38db8832487272224a8c33db995c) · 2026-12-15 | `—` / `—` | — |
| commerz | `8e783beaec` · 0 | [949a8bd7e8](https://github.com/axiomasoft/commerz/tree/949a8bd7e8e561fb13c15ef90a65c52df29b1f7a) · 2026-12-11 | `>=8.4 <8.7` / `>=8.4 <8.7` | [ac7044d4cd](https://github.com/axiomasoft/commerz/tree/ac7044d4cdcc866d4e66193e8e21aa86983a30df) · 12 |
| tariffler | `6cedbc6cae` · 0 | [6cedbc6cae](https://github.com/axiomasoft/tariffler/tree/6cedbc6cae105875cf68e4f64a029d99acea68b3) · 2026-12-04 | `>=8.4 <8.7` / `>=8.4 <8.6` | [6cedbc6cae](https://github.com/axiomasoft/tariffler/tree/6cedbc6cae105875cf68e4f64a029d99acea68b3) · 0 |
| billium | `535a5b2985` · 0 | [a3910f4407](https://github.com/axiomasoft/billium/tree/a3910f4407d253e0277cb75ee8fb3abe20a08654) · 2026-12-08 | `>=8.4 <8.7` / `>=8.4 <8.7` | [a3910f4407](https://github.com/axiomasoft/billium/tree/a3910f4407d253e0277cb75ee8fb3abe20a08654) · 0 |
| pubhub | — | [b516de6771](https://github.com/axiomasoft/pubhub/tree/b516de6771d350a75ab34824dbcf282deb44a218) · 2026-12-13 | `—` / `—` | — |
| erp-sdk | `2d9604c322` · 0 | [4f8a044b08](https://github.com/axiomasoft/erp-sdk/tree/4f8a044b08d43077ac7f4514da4ce864873b2046) · 2026-12-15 | `—` / `—` | [77fccec833](https://github.com/axiomasoft/erp-sdk/tree/77fccec83304ab4d82e4973383af726c9443e184) · 41 |
| flexcrm | `3434f94586` · 0 | [3434f94586](https://github.com/axiomasoft/flexcrm/tree/3434f94586ace857f7edddb5c6abd2ba54fd4470) · 2026-12-14 | `~8.6.0` / `—` | — |
| aifina | `4651a3d71a` · 0 | [49fd6381d3](https://github.com/axiomasoft/aifina/tree/49fd6381d32aefa53299b8b387da106c2de018d8) · 2026-12-15 | `—` / `—` | — |

## Фактические корни

Срез из корневых composer.json и composer.lock репозиториев и отдельно из каждого каталога apps. Перечислены выбранные точки сопряжения из packages и packages-dev. Звёздочка означает dev, @ — первые символы source.reference, при отсутствии source берётся dist.reference, для path это **не гарантия SHA кода**. В последнем столбце сравнение двух файлов с рабочим деревом по байтам. Совпадение двух отсутствующих lock не создаёт фиксации.

| Корень | PHP · Laravel require | Laravel · Filament · Livewire lock | Packman lock | Прочие опорные lock | Локальные json / lock |
|---|---|---|---|---|---|
| corex | ^8.4 · — | 13.44.1@8a8c4a84 · — · — | 0.1.2@d4eaf2ad | corex 2.0.x-dev@97f59034, tenant dev-main@6325c62d, azguard dev-main@42bdb639*, vaulter-core dev-main@b230f6e2 | = / = |
| packman | >=8.4 <8.7 · — | нет lock | — | — | другой / нет |
| tenant | >=8.4 <8.7 · — | 13.43.0@72aa7e15 · — · — | 0.1.2@1c1c84b6 | tenant 1.0.0@c7e58fc0 | другой / другой |
| azguard | >=8.4 <8.7 · — | 13.45.0@d511e1f6 · 5.12.5@5bc21f6e · 4.4.12@95088069 | 0.1.2@f2281e87 | azguard 2.0.0@75007e44 | другой / другой |
| vaulter | >=8.4 <8.7 · — | нет lock | — | — | = / нет |
| chatom | >=8.4 <8.7 · — | нет lock | — | — | = / другой |
| commerz | >=8.4 <8.7 · — | 13.45.0@d511e1f6 · — · — | 0.1.2@b6142491 | commerz 0.1.x-dev@9a640e54 | = / другой |
| tariffler | >=8.4 <8.7 · — | 13.44.1@8a8c4a84 · — · — | 0.1.2@v0.1.2 | tariffler dev-main@be1d27aa | = / = |
| billium | >=8.4 <8.7 · — | 13.42.0@f5c01f6b · — · — | 0.1.2@f4e120f7 | billium-core 0.1.x-dev@fae22282 | другой / другой |
| flexcrm | ~8.6.0 · — | нет lock | — | — | = / нет |
| flexcrm/apps/central | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b, commerz 0.1.0@f0f1cef3, tariffler 0.1.0@bdf49d4c, billium-core 0.1.0@2f27ab0e | = / = |
| flexcrm/apps/crm | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b, azguard 2.0.0@7747acd5, commerz 0.1.0@f0f1cef3 | = / = |
| flexcrm/apps/ai | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b, chatom 1.0.0@b8a9fcac | = / = |
| flexcrm/apps/feed | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b | = / = |
| flexcrm/apps/files | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b, azguard 2.0.0@7747acd5, vaulter-core 1.0.0@fe2047c9 | = / = |
| flexcrm/apps/messenger | ^8.6 · ^13.44 | 13.45.0@d511e1f6 · — · — | 0.1.2@39e5726c | tenant 1.0.0@b2fa852b, chatom 1.0.0@b8a9fcac | = / = |

## Граф CRM

Для каждого apps/* отдельно проверены conflict, отключение discovery и точные наборы Axioma из require против packages соответствующего lock. Приведены все прямые торговые зависимости (основной пакет назван core) и дополнительные транзитивные пакеты Commerz. Здесь и далее пути считаются от каталога соответствующего репозитория.

| Приложение | conflict | dont-discover | Commerz прямо → дополнительно | Axioma прямых / отсутствуют в lock |
|---|---|---|---|---|
| central | corex, commerz-subscriptions | * | core, pricing, promotions, sales → — | 22 / 0 |
| crm | corex | * | core, b2b, catalog, inventory, pricing, promotions, sales, shipping, stored-value, subscriptions → — | 22 / 0 |
| ai | corex | * | — → — | 12 / 0 |
| feed | corex | * | — → — | 14 / 0 |
| files | corex | * | — → — | 24 / 0 |
| messenger | corex | * | — → — | 16 / 0 |

## Какие выводы меняются

**Версии в [02](../02-ECOSYSTEM-EVIDENCE.md) оставлены как свидетельство первого среза.** В этом окружении нет указанных там грязных деревьев, каталога frontend у FlexCRM, локальных themeon и pubhub, локальных Rust crates у aiFINA и erp-sdk. Оба имени GitHub themeon и themeply дали один SHA. Высказанные раньше версии Vue и Nuxt по этому дереву CRM воспроизвести нельзя. Локальные отличия lock существенны. В tenant и commerz фреймворк локально 13.42.0, у azguard локально 13.42.0 с Packman 0.1.1 и Filament 5.11.4, Livewire 4.4.8. В billium локальный PHP ^8.6 и Packman 0.1.1, в chatom локальный Laravel 13.43.0 и Packman 0.1.2. У локального packman корневое требование ^8.4. В актуальных деревьях packman и vaulter нет корневых composer.lock. Состав из 02 с Filament 5.12.6 не переносим в спецификацию.

| Что проверено помимо HEAD | Различие и решение |
|---|---|
| CoreX, [корень](https://github.com/axiomasoft/corex/blob/84374d24600ddf9b76261a249f479024417a67a2/composer.json), packages/core/composer.json и products/flex-crm/composer.json | corex/monorepo требует flex/crm и задачи. В библиотеке axiomasoft/corex только framework, Illuminate, Packman core/schema/modules и базовые PHP/PSR зависимости. Отдельная flex/crm требует corex и corex-intl, operations у неё в require-dev. Собирать из библиотек. В 22 каталогах packages/ карта 02 остаётся ориентиром. Departments и Messaging внутри core нельзя объявить физически удалёнными настройкой. |
| CoreX lock → [Packman d4eaf2ad](https://github.com/axiomasoft/packman/tree/d4eaf2ad01d22a822368765d154ae51ff70981f2) → вершина, 187 отличающихся файлов | Прямое изменение поведения. В packages/modules/src/Laravel/RegistryRegistrar.php на pin регистрируется AllowAllActivationGate, на вершине TaggedModuleActivationGate через singletonIf. В Internal/Lifecycle/DatabaseModuleLifecycle.php:165 вызывается check, без политики отказ activation_gate_unconfigured, при нескольких политиках первый запрет решающий. ReadRegistryIntrospection.php:137 различает отсутствие политики и запрет. В обеих сборках нужен явный допуск хоста с проверкой реальной привязки. Затронуты SchemaSet, DefaultSchemaMigrator и ModulesMigrationBoundary. Не переносить результаты по номеру 0.1.2. |
| CoreX lock → [Tenant](https://github.com/axiomasoft/tenant/tree/6325c62d5a9c0afe1f7bce769b32b7b24c726294), [AzGuard](https://github.com/axiomasoft/azguard/tree/42bdb639d3ab4ea2571c3026113cac7727c88b18) из dev и [Vaulter](https://github.com/axiomasoft/vaulter/tree/b230f6e27b53c92145fa81be2fdeb89ea5c8ae03) | 420, 86 и 1592 изменённых файла соответственно, включая манифесты. Не доказательство поломки. В packages/access CoreX требует azguard, в packages/media — vaulter-core и vaulter-media, у последнего self.version на core. Тестировать реальные решения прав, pin и чтение производной. Явное подключение Tenant не нужно для одного аккаунта. |
| FlexCRM, [правила](https://github.com/axiomasoft/flexcrm/blob/3434f94586ace857f7edddb5c6abd2ba54fd4470/architecture/manifests/private-packages.json), AGENTS.md S21, manifests/{tenant-migrations,data-ownership,modules}.json | Корневой tooling конфликтует и с Laravel, и с CoreX. У apps путь .private-vendor, options.reference=config и сопоставление имён с версиями. Пример Packman 39e5726c в lock против 7e53f85475 в манифесте. CoreX здесь pattern_extract_only_monolith_forbidden, не установка. Реальное содержимое развёрнутого vendor не установлено. Проверку Laravel 13.45.0 во всех шести нельзя считать проверкой CoreX. S21 буквально запрещает миграции vendor в CRM. В CMS переносится контроль хоста, допускаются проверенные наборы поставщиков. |
| [Commerz pin CRM](https://github.com/axiomasoft/commerz/tree/ac7044d4cdcc866d4e66193e8e21aa86983a30df) → HEAD | 12 файлов, включая Sales Checkout::placeGroup, MultiOrderPlacementCoordinator, OrderPlacement и миграцию 2026_12_02_000001_create_commerz_order_groups.php. Уникальность cart_placements и восстановление результата проверять на выбранной версии и истории обновления. В flexcrm/modules/crm/Commerce/src/Infrastructure/Commerz SQL в Catalog, Pricing, Stock. У OrderBilling и Subscription свои вызовы. Три чтения из пяти — конкретный риск перехода на внешний Store. В modules/central/Billing уже свои BillingModuleManifest и Fiscal, отдельный владелец. |
| [aiFINA Cargo.toml](https://github.com/axiomasoft/aifina/blob/49fd6381d32aefa53299b8b387da106c2de018d8/Cargo.toml#L146), Cargo.lock и crates/aifina-licensing/src/lib.rs | Теперь зависимость git rev на 77fccec833, не соседний path. Сверены обе версии erp-sdk/crates/axioma-licensing/{schemas/axioma-entitlement-envelope.v1.schema.json,src/envelope_codec.rs}. В [текущем кодеке](https://github.com/axiomasoft/erp-sdk/blob/4f8a044b08d43077ac7f4514da4ce864873b2046/crates/axioma-licensing/src/envelope_codec.rs#L282) есть parse_and_verify_axlic_for_product. У v1.1 productCode обязателен, legacy v1 отдельно, envelopeVersion остаётся 1. Все три plane обязательны и схема закрыта. Это устраняет довод об отсутствии продукта в HEAD, сохраняет несовместимость минимального права. |
| PubHub, [plan/README](https://github.com/axiomasoft/pubhub/blob/b516de6771d350a75ab34824dbcf282deb44a218/plan/README.md) и 01–03 | В корне только plan. Код или работающий endpoint в этом дереве не обнаружены. О существовании сервиса вне него данных нет. Нужен контракт тестового издателя и локальный стенд отказов. |
| Themeply package.json, pnpm-lock.yaml, packages/{core,vite}/package.json | Workspace требует Node >=22.18.0, pnpm 11.10.0, отдельные пакеты >=22.12.0 и 0.0.0. Ни номер, ни прежний архив CRM сами по себе не идентифицируют сборку. Фиксировать исходное дерево, lock, среду и digest выходных CSS/JS. |
| Chatom packages/core/src/{Operations,Outbox}, Tariffler packages/{core,quotas,sponsorship}, Billium packages/ | Отдельные обязанности доставки сообщений, прав платформы и расчётов. Не добавлять в магазин ради тестового события или ключа. У Tariffler заявленный профиль Packman уже требования Composer и не покрывает PHP central. Проверка при интеграции остаётся у central даже при совпадающем pin. |

Проверку можно повторить через отдельный клон на полный SHA, сравнение `git diff --name-only <pin> <head>` и выбор `require`, `conflict`, `extra.laravel`, `repositories`, `packages`, `packages-dev` в указанных файлах. PHP, Composer, Artisan, миграции и тесты продуктов не запускались. [Что предстоит доказать](../wave1/experiments.md).
