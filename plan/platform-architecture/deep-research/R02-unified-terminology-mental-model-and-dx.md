# R02. Единая терминология, ментальная модель и Developer Experience (DX)

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции архитектора API, дизайнера Developer Experience (DX) и редактора технических стандартов PHP-экосистем. Результат нужен для создания **единого языка и единого инженерного стиля** по всей вертикали `Vendored libs → CoreX → FlexCMS → FlexStore / модули студий`, чтобы система выглядела и ощущалась так, будто её написала одна блестящая команда в один день. Реализацию не начинай.

- **A02-1.** Какой единый словарь терминов (**Ubiquitous Language**) и ментальная модель сделают связку `CoreX + FlexCMS` интуитивно понятной «с первого взгляда» — одновременно для PHP-разработчика, агентства/студии и контент-редактора?
- **A02-2.** Какая каноническая анатомия пакета, стиль фасадов/API, именование классов, конфигов, событий, ошибок и PHP-атрибутов должны стать **единым стандартом** от `AzGuard`/`Packman`/`Vaulter` до `CoreX` и `FlexCMS`?

**Границы со смежными исследованиями.** `R01` задаёт список и границы пакетов; `R03` — единый Module & Extension SDK; `R04` — слой операций/API и интеграцию с пакетами `CoreX`; `R11` — UX админ-панели. В предыдущей серии `DR-01`–`DR-26` эта тема **вообще не исследовалась**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код по случайным одноимённым репозиториям. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичных мировых CMS, фреймворков, стандартов и практик DX.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Технологический стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17, Blade, Tailwind / `@themeply/css`.
- **Поставка:** чистые namespace `CoreX\...` и `FlexCMS\...` (никаких `AxiomaStudio` и никаких публикаций на Packagist). Приватные библиотеки физически вендорены в `corex/extra/vendors/` (`packman`, `azguard`, `vaulter`, `chatom`, `tenant`), сам `CoreX` вшит в `flexcms/extra/corex/`, а `commerz` и `themeply` — в `flexcms/extra/vendors/`.
- **Цель владельца:** достичь ощущения монолитной ясности, как у 1С-Битрикс, Craft CMS или Statamic — единые понятия, единая структура каждого пакета, единые приёмы API. Неприкосновенного кода нет.

### 3.2. Текущий терминологический и структурный разнобой (конкретные факты)

**Наши сильные образцы (на которые хочется равняться):**
- `AzGuard` (`extra/vendors/azguard/packages/core/src/AzGuard.php`): один кристально чистый типизированный фасад (`check()`, `authorize()`, `withinScope()`, `actingAs()`, `panel()`, `storage()`, `panels()`), атрибуты `#[Api(since: '1.0')]` и `#[Internal('...')]`, структурированные ошибки.
- `Packman` (`extra/vendors/packman`): единые атрибуты `#[Api]`, `#[Spi]`, `#[Internal]`, метаданные в `composer.json` (`extra.packman.{schema-version, package-type, stability, profile, error-prefix, owns}`), стандартизованные ошибки RFC 9457 (`ProblemDefinition`).
- `CoreX` (`packages/*`): почти во всех 23 пакетах (`access`, `core`, `custom-fields`, `import-export`, `intl`, `media`, `notifications`, `operations`, `search`, `tasks`, `tenancy`, `tools`, `webhooks`, `workflow` и т. д.) есть последовательный скелет верхних директорий `src/`: `Contracts`, `Data`, `Enums`, `Errors`, `Exceptions`, `Internal`, `Laravel`, плюс `composer-dependency-analyser.php`, `phpstan.neon`, `pint.json`, `tests/`.

**Хаос имён и понятий в текущем `FlexCMS` (`packages/*`, 11 пакетов):**
1. **Пересекающиеся и неясные сущности для одного и того же:**
   - Страница / сущность контента: `Node`, `Document`, `DraftDocument`, `ValidatedDocument`, `PageBody`, `PageWorkspace`, `PageView`, `PageResponseAssembler`, `RecordRef`.
   - Секции / блоки / разметка: `Block`, `Placement`, `Slot`, `SectionBody`, `SharedSections`, `DeclarativeBlockModule`, `BlockSpec`, `BlockPresentation`, `BlockRegistry`.
   - Публикация / релизы: `Generation`, `Head`, `Candidate`, `PublicationCandidate`, `SealRevision`, `SealRequest`, `Release`, `ReleaseStore`, `ReleaseAssets`, `Delivery`, `VerifiedDelivery`, `Manifest`, `Snapshot`, `RecordSnapshot`, `Projection`.
   - Доступ и контекст: `TenantContext`, `DataScope`, `SiteScope`, `SiteDataContext`, `BoxedTenantContext`, `GuestWorkScope`, `SiteExecution`, `PublicExecution`, `Viewer`, `Principal`, `Grant`, `Access`, `EditorialAccess`, `SiteAccessGuard`, `CmsFilamentSurfaceGate`, `ExtensionGate`, `ActiveFormSubmissionGate`.
   - Расширяемость: `Module`, `Plugin`, `Extension`, `Package`, `Component`, `Contributor`, `Provider`, `Adapter`, `Bridge`, `Coordinator`, `Handler`.
   - Темы и внешний вид: `Theme`, `ThemeSelection`, `Variant`, `Override`, `ViewLayers`, `ViewContract`, `Tokens`, `Assets`.
2. **Непоследовательность структуры папок внутри `FlexCMS`:**
   - В `packages/content/src/` 81 файл и **9 классов лежат прямо в корне `src/`** (`ContentManager.php`, `CreateMenu.php`, `CreatePage.php`, `PageWorkspace.php`, `SaveDraft.php`, `SealRequest.php`, `SealRevision.php` рядом с папками `Editing/`, `Documents/`, `Preview/`, `Migration/`, `Console/`, `Http/`, `Filament/`, `Contracts/`, `Exceptions/`, `Internal/`, `Schema/`).
   - В `packages/publication/src/` одновременно существуют `Internal/SnapshotNormalizer.php` **И** `Support/SnapshotNormalizer.php`!
   - В `packages/sites/src/` классы `SiteManager`, `SiteScope`, `Viewer`, `Decision`, `Denied`, `Node`, `Editors`, `Authorize`, `ActionRequest`, `ResolveSite` лежат вперемешку прямо в корне `src/`, рядом с `Access/`, `Admin/`, `Auth/`, `Capabilities/`, `Context/`, `Contracts/`, `Fields/`, `Installation/`, `Internal/`, `Queries/`, `Queue/`, `Support/`.
   - В `packages/storefront/src/` лежат `Filament/CatalogPage.php` рядом с `Filament/StoreCatalogPage.php` и `Filament/StoreOrdersPage.php` рядом с `Filament/Orders/OrderListPage.php`!
   - Ошибки в разнобой: где-то `Denied`, где-то `ContentException`, где-то `PublicationException`, где-то `PickupDomainException`, где-то RFC 9457 `ProblemDefinition`.
   - Непоследовательность суффиксов: одни команды называются глаголами (`CreatePage`, `SaveDraft`, `Publish`, `AllowPublication`, `RevokeGrant`, `HideExtension`), другие — существительными (`SiteExportCommand`, `StorefrontInstallStep`), менеджеры то `ContentManager`, то `MediaManager`, то `FormManager`, то `ChatManager`, то `SiteManager`, а в `storefront` вообще нет менеджера.
   - Имена пакетов вызывают отторжение: `media-publication`, `studio-pickup`, `delivery`.

## 4. Мировые системы и ориентиры для глубокого сравнения

Изучи, как лучшие платформы достигают ощущения «понятно с первого взгляда» и безупречного DX:
1. **Craft CMS (5.x)** — эталонная простота словаря (`Element`, `Section`, `Entry`, `Entry Type`, `Field`, `Matrix`, `Site`, `Asset`, `Volume`, `Transform`, `User Group`, `Global`).
2. **Statamic (5.x)** — чистейшая ментальная модель (`Collection`, `Entry`, `Blueprint`, `Fieldset`, `Nav`, `Taxonomy`, `Asset Container`, `Global`, `Addon`, `Antlers/Blade`).
3. **1С-Битрикс** — как за счёт единого словаря в коде, админке и документации (`Модуль`, `Компонент`, `Шаблон сайта`, `Инфоблок`, `Раздел`, `Элемент`, `Свойство`, `Сайт`) миллионы разработчиков говорят на одном языке.
4. **Laravel & Spatie Packages** — эталонный PHP/Laravel DX (единые соглашения именования, структура `src/`, Action/Data паттерны, ServiceProvider-конвенции, предсказуемый config/lang/views).
5. **Payload CMS 3 / Stripe API** — образцовый минимализм и согласованность терминов, ошибок и публичного SDK.

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Единый глоссарий платформы (Ubiquitous Language, 35–45 понятий)
Таблица: **Термин (EN) | Русский термин (в админке/доках) | Строгое определение (1 фраза) | Уровень-владелец (`Vendor`/`CoreX`/`FlexCMS`/`FlexStore`) | ЗАПРЕЩЁННЫЕ синонимы (что вычистить из кода!)**.
Обязательно покрой домены: платформа/модули, контекст/сайты/доступ, контент/страницы/блоки, схемы/поля, медиа/ассеты, публикации/версии/маршруты, темы/витрина, формы/события, ошибки/операции.

### 5.2. Эталонное дерево папок пакета (канонический шаблон)
Покажи два точных дерева:
1. Эталонный пакет **`CoreX`** (библиотека / capability, например `corex/media`).
2. Эталонный модуль **`FlexCMS`** (например, `flexcms/content` и опциональный модуль `flexcms/forms` с блоками, Filament-UI, миграциями, переводами, тестами).

Обоснуй правило: «максимум N файлов в корне `src/`», где лежат `Contracts`, `Data`, `Enums`, `Errors`, `Exceptions`, `Actions`/`Queries`, `Events`, `Internal`, `Laravel`, `Filament`, `Blocks`, `database`, `config`, `resources`, `tests`.

### 5.3. Единый стандарт публичного API и стиля кода
Сформулируй чёткие, проверяемые PHPStan/Pint/Rector/Arch-тестами правила:
- Когда нужен фасад (как `AzGuard` / `CoreX`), а когда DI-интерфейс или Action/Query.
- Именование классов: `Action`/`Command` vs `Query` vs `Manager` vs `Repository` vs `Registry` vs `Contributor` vs `Guard` vs `Policy`.
- Единый контракт ошибок (перевод всего `FlexCMS` на RFC 9457 `ProblemDefinition` + `error-prefix` из `Packman`).
- Единое использование `#[Api]`, `#[Spi]`, `#[Internal]`, `readonly` DTO, `final`, `strict_types`, enum'ов, типизированных ID (UUID / ULID / Value Objects).
- Именование конфигов, ключей переводов (RU/EN), маршрутов, событий, прав доступа (`module.resource.action`), таблиц БД и CLI-команд.
- 3 коротких эталонных PHP-примера («Плохо сейчас» → «Эталон vNext»).

### 5.4. Сценарий «Первые 15 минут нового разработчика» + каталог антипаттернов нейминга
Опиши пошаговый онбординг PHP-разработчика, впервые открывшего репозиторий `FlexCMS + CoreX` (какие 5 файлов/папок он открывает и что мгновенно понимает), и дай список **топ-12 антипаттернов нейминга и стиля**, с которыми мы боремся (на реальных примерах из раздела 3.2: `media-publication`, `studio-pickup`, `Denied`, двойные `SnapshotNormalizer`, `CatalogPage`+`StoreCatalogPage`, россыпь классов в корне `src/` и т. д.).

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Один термин на двух уровнях** (например, `Media`, `Panel`, `Scope`, `Plugin`, `Settings`): как избежать путаницы между `CoreX\Media` и `FlexCMS\Media`, `AzGuard\Panel` и `Packman\Panel` и `Filament\Panel`?
2. **Русская админка vs английский код:** как синхронизировать словарь между PHP-классами, API-контрактами, документацией для студий и русским интерфейсом редактора (например, `Content Type` ↔ «Тип контента», `Collection` ↔ «Коллекция», `Asset` ↔ «Файл»)?
3. **Разница между `Module`, `Plugin`, `Extension`, `Addon`, `Block`, `Package`:** проведи жёсткую границу на реальных примерах (`FlexStore`, `Chat`, `Contact`, `Notice`, студийный модуль клиента, Composer-пакет).
4. **Действия и запросы (`CreatePage` vs `SaveDraft` vs `Publish`):** нужен ли суффикс `Action`/`Command`/`Query`/`Handler`, чтобы классы не сталкивались с моделями и не превращались в нечитаемую простыню?
5. **Публичный API vs внутренние детали:** как студийный разработчик в IDE мгновенно отличает стабильный контракт (который можно импортировать) от `Internal` (который сломается при обновлении)?
6. **Эволюция терминов в живом проекте:** как безопасно переименовать термины и таблицы, сохраняя совместимость и автоматизируя проверку через архитектурные тесты / naming-lint?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** не приведёт ли жёсткий стандарт папок (`Contracts/Data/Enums/Errors/Exceptions/Internal/Laravel/...`) к раздуванию пустых директорий и бюрократии в маленьких модулях вроде `forms` (13 файлов) или `chat` (10 файлов)? Предложи профили «Компактный модуль» vs «Крупный пакет» с едиными правилами!
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, переусложнённый DDD со слоями `Domain/Application/Infrastructure/Presentation` ради 150-строчного модуля).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на официальные гайды мировых CMS/Laravel/Spatie с версиями. Не выдумывай несуществующие файлы нашей системы.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R02.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A02-1 и A02-2 (резюме)`
2. `## 2. Как лучшие платформы создают ясность с первого взгляда`
3. `## 3. Единый глоссарий, стандарт пакета и API (четыре артефакта)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Проверка «маленький модуль vs крупный пакет» и автоматический линтер`
6. `## 6. План внедрения стандарта и связи с R01, R03, R04, R11`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, деревья каталогов и короткие PHP-примеры допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
