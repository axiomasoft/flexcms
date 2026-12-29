# R10. Единая архитектура Identity, Access, Multi-Site и Multi-Tenancy

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции архитектора систем безопасности, идентичности (IAM/RBAC/ABAC) и мультитенантных веб-платформ. Сейчас в нашей экосистеме образовалось **5 перекрывающихся слоёв** контекста и доступа (`azguard/*`, `tenant/*`, `corex/access`, `corex/tenancy`, `flexcms/sites`). Нужно распутать их в **одну кристально понятную, прогрессивную, безопасную архитектуру** на базе нашего сильного пакета `AzGuard`. Реализацию не начинай.

- **A10-1.** Как распутать 5 конкурирующих слоёв (`azguard/*`, `tenant/*`, `corex/access`, `corex/tenancy`, `flexcms/sites`) в **ОДНУ** прозрачную иерархию контекстов (`Installation → Tenant [опц.] → Site → Locale/Channel`), одинаково чисто работающую в простом одиночном сайте, агентском мультисайте и SaaS-мультитенантности?
- **A10-2.** Как сделать **`AzGuard`** (вместе с `azguard/filament`, `azguard/scopes`, `azguard/audit`) **единым стандартом прав** по всей системе — для системных задач, администраторов, редакторов, покупателей, гостей, API-токенов и AI-агентов (на уровне модуля, сущности, записи и поля)?

**Границы со смежными исследованиями.** `R01` задаёт пакетные границы; `R03` — регистрацию прав через Module SDK; `R04` — гостевые/AI-субъекты в `corex/operations`; `R09` — доступ к файлам; `R11` — отображение прав в админке Filament 5. Данный промпт **распутывает реальные 5 слоёв**, возникшие после реализации прошлого `DR-06`.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичных мировых CMS, IAM-подходов и PostgreSQL RLS практик.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17.
- **Поставка:** чистые namespace `CoreX\...` и `FlexCMS\...`; `azguard` и `tenant` физически вендорены в `corex/extra/vendors/`.

### 3.2. Реальные 5 перекрывающихся слоёв доступа и контекста (факты кода)

1. **`corex/extra/vendors/azguard` (4 пакета — наш эталонно чистый код!):**
   - `azguard/core`: типизированный фасад `AzGuard` (`check()`, `authorize()`, `withinScope()`, `actingAs()`, `panel()`, `storage()`, `panels()`), `PanelRegistry`, `PanelBuilder`, `PanelProvider`, `Permissions`, `Roles`, `Policies`, `Storage`, `Sources`, `Tenancy`, `#[Api]`/`#[Internal]`.
   - `azguard/filament`: готовый `AzGuardPlugin` с UI управления ролями, правами, ресурсами.
   - `azguard/scopes`: `AssignmentScope` (скоупинг назначения ролей на конкретную сущность — например, редактор сайта A, но не сайта B!).
   - `azguard/audit`: журнал изменений ролей и прав.
2. **`corex/extra/vendors/tenant` (4 пакета):**
   - `tenant/core` (`DataScope`, `TenantRuntime`), `tenant/laravel`, `tenant/panels`, `tenant/postgres` (PostgreSQL RLS).
3. **`corex/packages/access` (56 файлов):**
   - RBAC/ACL, видимость записей, матрицы ролей, прямые гранты поверх `azguard/core`.
4. **`corex/packages/tenancy` (212 файлов — НЕ используется во FlexCMS!):**
   - `Account`, `Workspace`, `Authentication`, `DomainTrust`, `Identity`, `Impersonation`, `Membership`, `Provisioning`, `Runtime` поверх `tenant/core`.
5. **`flexcms/packages/sites` (61 файл — 5-й самодельный слой!):**
   - `SiteScope`, `SiteKey`, `SiteUser`, `SiteUserProvider`, `EditorialAccess`, `Editors`, `Authorize`, `ActionRequest`, `Decision`, `Denied`, `Viewer`, `ViewerKind`, `SiteAccessGuard`, `SiteFieldPolicy`, `CmsFilamentSurfaceGate`, `BoxedTenantContext`, `GuestWorkScope`, `SiteDataContext`, `SiteExecution`, `PublicExecution`, `SitePrincipalAuthority`, `Queue/{PrepareSiteWork,RunSiteWork,SiteJobPayload}`.
   - Плюс в `packages/content` — свой `Internal/ContentAuthorizer`; в `packages/publication` — свой `Internal/PublicationAuthorizer` и `ExtensionGate`; в `packages/forms` — свой `GuestPrincipal` и `ActiveFormSubmissionGate`; в `packages/storefront` — свой `Access/CartAccess` и `GuestPrincipal` (дублирует класс из `forms`!).

**Боль владельца:** у нас уже написан классный `AzGuard` с `scopes`, `audit` и готовым `filament`-UI, но вместо того чтобы просто и естественно строить права на нём, в каждом пакете `FlexCMS` расплодились свои `Authorizer`, `Gate`, `Guard`, `Viewer`, `GuestPrincipal` и 5 конкурирующих представлений контекста.

## 4. Мировые системы и ориентиры для глубокого сравнения

1. **Craft CMS 5** — `Sites` / `Site Groups` + `Users` / `User Groups` + гранулярные права по сайтам, секциям, языкам и томам ассетов (эталон простоты в UI!).
2. **Magento 2** — иерархия `Global → Website → Store → Store View` и дерево ACL-ресурсов (сила чёткой иерархии областей + уроки сложности).
3. **Directus (11.x)** — **Composable `Policies`** (пользователь получает роли + политики, условия фильтрации строк и whitelist полей — мощь ABAC без боли!).
4. **Drupal 10/11** — `Permissions`, `Roles`, `Entity Access`, `Domain Access` (контроль видимости на уровне записи и поля).
5. **1С-Битрикс** — понятные всем «Сайты», «Группы пользователей», «Уровни доступа» (`D/R/U/W/X`) и почему грубые уровни без контекста сайта/поля устарели.
6. **Laravel 13 + Filament 5 Multi-Tenancy** — нативный опыт работы с `Tenant`, `Scoped` контекстами, очередями и Octane (защита от утечек состояния между запросами!).

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Единая иерархия контекстов и матрица ответственности 5 слоёв
- Чётко покажи **кто за что отвечает** в целевой системе: `Tenant` vs `AzGuard` vs `CoreX\Access` vs `CoreX\Tenancy` vs `FlexCMS\Sites` (какие классы/слои **слить или удалить**, а какие оставить!).
- Нарисуй Mermaid-схему единого контекста: `Installation → Tenant [опц., по умолчанию 1 boxed] → Site → Locale / Channel`, и покажи, как ровно этот один контекст безопасно течёт через **HTTP-запрос, Blade, REST API, Livewire, Filament, Queue Job, CLI/Cron, Кэш и PostgreSQL** (с обязательным сбросом в `finally` для Octane/воркеров!).

### 5.2. Единая модель субъектов и авторизации поверх `AzGuard`
Опиши **единый контракт** для всех 6 типов субъектов:
`System`, `Staff/Admin`, `Editor` (в т. ч. привязанный к конкретному сайту через `azguard/scopes`!), `Customer/Member` (покупатель магазина / участник чата / личный кабинет), `Guest` (анонимный посетитель), `ApiToken / AiAgent`.
Покажи, как исчезают дубли `GuestPrincipal` (в `forms` и `storefront`), `ContentAuthorizer`, `PublicationAuthorizer`, `SiteAccessGuard`, `EditorialAccess` — и всё сводится к **одному** `AzGuard` + `CoreX\Access` (приложи короткий PHP 8.5 эскиз проверки прав на чтение/запись/публикацию страницы и поля `seo_title`).

### 5.3. Модель прав: модуль → сущность → запись → поле + UI в `azguard/filament`
- Каноническая схема имён прав (`{module}.{resource}.{action}` и полевые права `{module}.{resource}.field.{field}.{read|write}`), плюс пресеты ролей из коробки (`Owner`, `Administrator`, `Editor`, `Author`, `Store Manager`, `Support`, `Customer`).
- Как каждый модуль декларирует свои права один раз (в едином Module SDK из `R03`), и они автоматически появляются в красивом UI `azguard/filament` без ручного `app()->tagged(ModulePermissionContributor::class)`.
- Как работает аудит изменений прав через `azguard/audit`.

### 5.4. Три режима развёртывания на ОДНОМ и том же коде
Сравнительная таблица (и конфигурация без ветвления бизнес-логики!):
1. **Single-Site Box** (1 сайт, 1 БД, 0 лишнего SaaS-кода и 0 RLS-накладных расходов).
2. **Multi-Site Agency** (1 компания управляет 5–20 сайтами/лендингами/магазинами в одной админке, общие и раздельные редакторы и медиа).
3. **Multi-Tenant SaaS** (независимые клиенты с жёсткой изоляцией через `tenant/postgres` RLS и `corex/tenancy`, кастомные домены, имперсонация поддержки).

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Утечка контекста в воркере/Octane:** запрос сайта A бросил исключение, следующим обрабатывается запрос сайта B (или job из очереди, поставленный сайтом A) — как на 100% исключить смешение данных?
2. **Редактор имеет права на Сайт A (полные), на Сайт B (только чтение черновиков) и 0 прав на Сайт C** — как ведут себя меню Filament, глобальный поиск, медиабиблиотека и API?
3. **Разделение Staff-администратора и Покупателя (`Customer`):** один и тот же человек (один e-mail) покупает в магазине и одновременно является редактором блога — одна таблица `users` или раздельные guard'ы/таблицы (урок Craft vs Magento vs Shopify)?
4. **Прямая попытка открыть чужой черновик или скрытое поле** через REST API, GraphQL/MCP или прямой PHP-запрос.
5. **Отключение прав редактора, пока у него открыта вкладка редактора страницы** — что происходит при нажатии «Сохранить» и «Опубликовать» (и что с уже выданным preview-ticket)?
6. **Добавление 2-го домена или подпапки для языковой версии** (`site.ru`, `site.ru/en/`, `en.site.ru`, `brand2.ru`) — как резолвер однозначно выбирает `Site` + `Locale` + `Channel` и защищается от Host-Header Injection?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** не создаёт ли `AzGuard + CoreX\Access + Tenant` избыточную абстракцию для простого сайта-визитки на 1 администратора? Покажи, как в режиме `Single-Site Box` пользователь вообще не видит сложности мультисайта и тенантности!
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, включение PostgreSQL RLS и полного `corex/tenancy` SaaS-провижининга по умолчанию на каждой коробочной установке).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на официальную документацию мировых платформ с версиями.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R10.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A10-1 и A10-2 (резюме)`
2. `## 2. Сравнение моделей Sites / Access / Tenancy в мировых CMS`
3. `## 3. Единый контекст, модель субъектов и AzGuard-стандарт (четыре артефакта)`
4. `## 4. Шесть граничных случаев`
5. `## 5. UX простоты для Single-Site vs мощь для SaaS`
6. `## 6. План распутывания 5 слоёв и связи с R01, R03, R04, R09, R11`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, короткие PHP-эскизы и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
