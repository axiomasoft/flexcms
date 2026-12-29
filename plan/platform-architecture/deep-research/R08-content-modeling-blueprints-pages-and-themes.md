# R08. Единая модель контента: Страницы, Content Types/Blueprints, Блоки, Темы и Публикации

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции главного архитектора контент-ядра CMS. В текущем `FlexCMS` контентная часть оказалась разорвана между **5 разными местами** (`content`, `publication`, `render`, демо-пакет `studio-pickup` и неиспользуемый `corex/custom-fields`). Нужно собрать из них **одну безупречную, интуитивную, монолитно-цельную подсистему контента и тем**. Реализацию не начинай.

- **A08-1.** Как объединить `content`, `publication`, `render`, вытащенный из `studio-pickup` движок code-first типов и `corex/custom-fields` в единую, кристально ясную доменную модель (**Страницы, Коллекции/Типы контента с физическими таблицами PG, Пользовательские поля, Блоки, Общие секции, Меню, Таксономии, Глобалы, Ревизии и Поколения публикаций**)?
- **A08-2.** Как устроить систему **Тем, Блоков/Компонентов и Переопределений** (с прозрачным слоем кастомизации студии в духе `/local/` или child-themes), чтобы верстальщик и разработчик получали удовольствие от работы, а обновления ядра и тем никогда не ломали клиентские сайты?

**Границы со смежными исследованиями.** `R01` задаёт итоговые имена пакетов; `R02` — словарь терминов; `R03` — регистрацию блоков/тем через единый Module SDK; `R09` — Media/DAM; `R11` — экраны редактора в Filament 5. Данный промпт **объединяет и пересобирает** разрозненные решения прошлых `DR-07`, `DR-08`, `DR-10`, `DR-12` в **одну непротиворечивую подсистему**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичной документации мировых CMS (Craft, Statamic, October Tailor, Payload, Shopify OS 2.0, Битрикс и др.).

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17, Blade, Tailwind / `@themeply/css`.
- **Поставка:** самодостаточная коммерческая платформа (`CoreX\...` + `FlexCMS\...`), без Packagist и `AxiomaStudio`.

### 3.2. Реальное текущее устройство контента и тем (5 разрозненных мест)

1. **`packages/content` (81 файл):**
   - Страницы, меню, общие секции (`Documents/*`: `DocumentKey`, `DraftDocument`, `PageBody`, `SectionBody`, `MenuBody`, `Placement`, `Slot`, `Revision`, `ReferenceSet`, `CollectReferences`, `InternalLink`, `ImageUse`, `StrictJsonDecoder`, `ValidateDocument`).
   - Редактор и диффы (`Editing/*`: 24 файла — `BlockPalette`, `BlockTreeController`, `DraftSaveCoordinator`, `FieldOrigin`, `ImpactPreview`, `SharedSections`, `SlotDiffEngine`, `SlotFormMapper`).
   - Превью и инспектор (`Preview/*`: 10 файлов — `BlockPreviewRegistry`, `InspectorEvaluator`, `IssuePreview`, `PreviewSelection`, `PreviewTicket`).
   - 16 встроенных блоков в `packages/content/blocks/`: `Breadcrumbs`, `CtaBanner`, `Divider`, `FaqAccordion`, `FeatureGrid`, `Gallery`, `Group`, `Heading`, `Hero`, `Image`, `Link`, `RichText`, `Stats`, `Testimonial`, `Text`, `TextMedia`.
   - Затесавшийся сюда же `Migration/SiteBundleExporter` + `SiteBundleImporter`.
2. **`packages/publication` (76 файлов):**
   - Атомарные поколения публикаций (`Publish`, `PreparePublication`, `CompareImpact`, `PublicationSnapshotBuilder`, `CandidateStore`, `GenerationRows`).
   - Маршрутизация и редиректы (`Routes/CompileRoutes`, `RouteNormalizer`, `Redirects/RedirectManager`), SEO (`SitemapGenerator`, `RobotsGenerator`), `Http/V1/PageMapper`, кэш (`LaravelPageCache`, `PersistentReleaseStore`).
   - 6 отдельных реестров (`BlockApiProjectorRegistry`, `BlockSnapshotRegistry`, `PublicBlockPresenterRegistry`, `ReservedSubtreeRegistry` и др.).
   - Плюс `app/Publication/` (14 файлов ручного клея!).
3. **`packages/render` (36 файлов):**
   - `Compiler/*` (`BlockDefinitionCompiler`, `BlockDiscovery`, `OverrideAssetResolver`, `RegistryCacheWriter`).
   - `Themes/*` (`BuildLayers`, `BuildTokens`, `CheckOverride`), `ResolveVariant`, `Assets/CollectAssets`, `Formatting/SafeRichTextRenderer`, `BlockDataSourceRegistry`.
4. **`packages/studio-pickup` (48 файлов — демо-пакет, протекающий в `packages/`!):**
   - Внутри него спрятан мощный прототип code-first движка типов контента: `Types/TypeDefinition`, `Types/Field`, `Types/PickupPointType`, `Schema/CompilePickupType`, `Schema/FormProposal`, `Schema/ProposalDiffBuilder`, `Schema/ProposalImporter`, `Schema/ProposalPhpAstVerifier`, `Schema/SchemaSnapshot`, `Generated/PickupPointFields`, `Commands/BackfillDistrict`, `Queries/PreparePointSnapshot`, `Queries/ConfirmPointSnapshot`.
5. **`corex/packages/custom-fields` (95 файлов — НЕ используется в FlexCMS!):**
   - Версионируемые схемы пользовательских полей (`Schemas`, `Types`, `Values`, `Query`) с JSONB-хранением в PostgreSQL.
6. **`themes/`:** `agency/` (`blocks/`, `theme.json`, `tokens.json`) и `showcase/` (`theme.json`, `tokens.json`), плюс `extra/vendors/themeply/css`.

**Главная боль:** студия хочет за 5 минут создать новый тип контента («Новости», «Кейсы», «Услуги», «Вакансии», «Филиалы», «FAQ»), задать поля, шаблоны списка и карточки, вывести их блоком на главной странице и связать с меню и SEO — **в одном очевидном месте**. Сейчас же это разбросано по `content`, `publication`, `render`, `studio-pickup` и `custom-fields`.

## 4. Мировые системы и ориентиры для глубокого сравнения

1. **Craft CMS 5** — `Elements`, `Sections` (Singles / Channels / Structures), `Entry Types`, `Matrix` (в v5 переосмысленный как nested entries!), `Sites`, шаблоны Twig.
2. **Statamic 5** — `Blueprints`, `Fieldsets`, `Collections`, `Taxonomies`, `Globals`, `Navs`, `Forms`.
3. **October CMS Tailor** — YAML/code blueprints → автоматическая генерация физических таблиц БД, миксины, разные режимы (`single`, `stream`, `structure`).
4. **Payload CMS 3** — `Collections`, `Globals`, `Blocks`, `Fields`, строгая типизация.
5. **1С-Битрикс (Инфоблоки 2.0 + Компоненты 2.0 + `/local/`)** — почему студиям так удобно делить сайт на разделы/элементы/свойства и переопределять шаблон компонента в теме.
6. **Shopify Online Store 2.0** — `Templates (JSON)`, `Sections`, `Blocks`, `Presets`, строгие `schema` для каждой секции и понятная иерархия переопределений.

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Единая доменная модель контента (ER / концептуальная диаграмма)
Нарисуй Mermaid `erDiagram` или `flowchart TD` и точно проведи границу между **3 разными механизмами хранения** (чтобы они наконец перестали конкурировать!):
1. **Content Types / Blueprints** (структурированные сущности с физическими таблицами PostgreSQL: Новости, Кейсы, Услуги, Филиалы, Сотрудники, Вакансии — индексация, FK, фильтрация по 10 полям, генерация DTO/форм/API!).
2. **`CoreX\CustomFields` (JSONB)** — когда именно оправданы гибкие расширяемые поля (например, доп. поля к профилю/заявке/системной сущности без ALTER TABLE от каждого клиента).
3. **Page / Block Documents (JSONB + индекс ссылок)** — свободная композиция страниц, вложенных блоков, общих секций и меню в привязке к неизменяемым ревизиям и поколениям публикаций.

### 5.2. Архитектура движка Content Types / Blueprints (освобождаем из `studio-pickup`!)
Спроектируй первую полноценную подсистему Content Types (поддерживающую 3 вида по аналогии с Craft/Tailor: `Single`, `Collection/Stream`, `Structure/Tree` + `Taxonomy`):
- Где лежат определения (code-first PHP-классы или YAML? Как синхронизируются с изменениями через UI админки — в духе `FormProposal → PHP diff → Migration` из `studio-pickup`!).
- Как из одного определения генерируются: миграция `Packman\Schema`, Eloquent-модель/DTO/PHPStan-типы, Filament-ресурс (форма + таблица + фильтры), правила валидации, публичные URL и проекция для `corex/operations` / `corex/search`.
- Приведи **полный PHP 8.5 эскиз** объявления типа контента `CaseStudy` («Кейс портфолио» с SEO, датой, категорией-таксономией, галереей, связью с услугами и блоком контента).

### 5.3. Каноническая структура папки Блока и папки Темы
- Точное дерево одной папки **Блока** (например, `blocks/Hero/` — определение полей, варианты шаблонов Blade, CSS/JS, превью-изображение для палитры, переводы, тестовые фикстуры, презентация для API/JSON).
- Точное дерево одной папки **Темы** (например, `themes/agency/` — `theme.json`, дизайн-токены `@themeply/css`, layout'ы, переопределения блоков, шаблоны типов контента, правила одного родителя / локального слоя проекта).
- Строгий алгоритм разрешения шаблона (например, `Project override → Theme → Parent Theme → Module/Block package`) + команда `theme:audit` для поиска устаревших переопределений после обновления.
- Как хранить **16 базовых блоков**: оставить внутри ядра контента или вынести в отдельный пакет `blocks-core` / `theme-starter`?

### 5.4. Сквозной пайплайн публикации, URL, SEO и кэша
Покажи единый, прозрачный поток:
`Draft (редактируемый черновик) → Live Preview (подписанный ticket + Source Maps) → Impact Check (где ещё используется общая секция/изображение/URL) → Atomic Publish (смена generation сайта в одной транзакции PG) → Routes/Redirects/Sitemap/Robots/Cache`.
Отдельно покажи, как ведут себя **списочные/динамические данные** (например, блок «Последние 6 кейсов» или «Пункты выдачи»): снимок при публикации vs живое чтение с инвалидацией по тегу/поколению!

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Перемещение раздела каталога/новостей** с 200 дочерними страницами: как автоматически обновляются URL, хлебные крошки, меню, `canonical` и 301-редиректы без циклов?
2. **Обновление поля типа контента в коде** (например, поле `city` превратилось в связь с таксономией `City`) на живом сайте с 50 000 записей и открытыми черновиками.
3. **Смена активной темы сайта** (`agency` → `corporate`): какие блоки/данные переносятся на 100%, а что делать с вариантами, которых нет в новой теме?
4. **Общая секция («CTA перед футером»)** используется на 85 страницах: редактор меняет заголовок секции — покажи точный UX подтверждения масштаба и атомарного переключения всех 85 страниц.
5. **Удаление типа блока или переименование поля** в новой версии пакета: как безопасно открыть и отобразить историческую ревизию `r7` годичной давности?
6. **Нестандартный запрос студии:** клиент просит **свой тип контента «Вакансии»** с привязкой к отделам, фильтром по городу и зарплате, и формой отклика прямо на странице — посчитай точное число файлов и шагов для разработчика!

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** не окажется ли, что физическая таблица PostgreSQL на каждый тип контента создаёт хаос из 50 таблиц на большом портале (и ад с миграциями при добавлении поля через UI)? Чётко определи границу, когда нужна таблица, а когда `JSONB`/общая таблица `entries`.
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, произвольные PHP-выражения или eval-формулы внутри полей в админке, как иногда делают через небезопасные сниппеты).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на официальную документацию мировых CMS с версиями.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R08.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A08-1 и A08-2 (резюме)`
2. `## 2. Уроки Craft, Statamic, Tailor, Payload, Битрикса и Shopify OS 2.0`
3. `## 3. Единая контент-модель, Blueprints, Блоки, Темы и Публикация (четыре артефакта)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Проверка «Таблица на тип vs Общая таблица Entries vs JSONB»`
6. `## 6. План объединения content + publication + render + studio-pickup и связи с R01, R03, R07, R09, R11`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, короткие PHP-эскизы, деревья папок и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
