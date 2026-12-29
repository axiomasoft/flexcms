# R11. Информационная архитектура и коммерческий UX админ-панели на Filament 5

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции ведущего UX-архитектора административных панелей (Control Panel / Studio) и эксперта по **Filament 5 + Livewire 4**. Админ-панель — это **лицо коммерческого продукта**: именно по ней клиент, маркетолог и студия решают, выглядит ли `FlexCMS` как зрелая монолитная система мирового уровня (уровня Craft CP, Statamic CP, Directus Studio, Shopify Admin) или как сборная солянка из разрозненных страниц. Реализацию не начинай.

- **A11-1.** Какой должна быть целостная **информационная архитектура, навигация и UX** админ-панели `FlexCMS` на **Filament 5 + Packman Panels + AzGuard Filament** (включая опциональные `FlexStore`, `Forms`, `Chat`, `Extensions`, настройки и инструменты разработчика)?
- **A11-2.** Как организовать **декларативное расширение админки модулями** через уже существующие `packman/panels` + `packman/filament` + `azguard/filament`, полностью устранив самодельные `AdminPanelPluginRegistry`, `CmsFilamentSurfaceGate`, ручные Blade-бриджи в `app/Bridge/Admin/` и `app/Publication/PublicationPanel.php`?

**Границы со смежными исследованиями.** `R03` задаёт контракт регистрации в Module SDK; `R07` — паттерны Live Preview / Visual Editing; `R08` — Content Types/Blueprints; `R09` — Media Library; `R10` — роли и переключение сайтов. В отличие от старого `DR-12` (который разбирал только редактор одной страницы), здесь проектируется **вся коммерческая админ-панель целиком**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичной документации Filament 5, Livewire 4 и UX мировых админ-панелей.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, **Filament `^5.0`**, **Livewire `^4.0`**, PostgreSQL 17, Tailwind / `@themeply/css`.
- **Поставка:** самодостаточная коммерческая платформа (`CoreX\...` + `FlexCMS\...`), без Packagist и `AxiomaStudio`.

### 3.2. Текущее состояние админки (хаос и дублирование!)

**Что уже есть сильного, но почти не используется системно:**
- `corex/extra/vendors/packman/packages/panels` (`PanelBuilder`, `SavedViews`).
- `corex/extra/vendors/packman/packages/filament` (`PackmanFilamentPlugin`, формы, security).
- `corex/packages/panels` (5 файлов — мост доверенного контекста CoreX для `packman/panels`).
- `corex/extra/vendors/azguard/packages/filament` (`AzGuardPlugin` — готовый UI ролей, прав, пользователей/назначений).

**Что сейчас разбросано по пакетам `FlexCMS` и `app/`:**
- `app/Filament/`: `Pages/Dashboard.php`, `Widgets/SiteOverviewWidget.php`.
- `app/Providers/Filament/AdminPanelProvider.php` + **`app/Bridge/Admin/`** (8 файлов: `AdminPanel`, `SitePanel`, `EditNode`, `RequireSite`, `ResetAuthentication`, `SiteRoutes`, отдельные Blade `editor.blade.php`, `page.blade.php`!) + **`app/Publication/PublicationPanel.php`** (ещё одна отдельная панель вне Filament!).
- `packages/sites`: `Admin/AdminPanelPluginRegistry.php`, `Admin/CmsFilamentSurfaceGate.php`, `Admin/EditorsPage.php`, `Admin/SiteSettingsPage.php`, `Admin/SitesFilamentPlugin.php`.
- `packages/content`: `Filament/PagesPage.php`, `EditPage.php`, `PageEditorPage.php`, `MenusPage.php`, `ContentFilamentPlugin.php`.
- `packages/publication`: `Filament/PublicationPage.php`, `RedirectsPage.php`, `PublicationFilamentPlugin.php`.
- `packages/media-publication`: `Filament/MediaLibraryPage.php`, `MediaFilamentPlugin.php`.
- `packages/forms`: `Filament/InboxPage.php`, `FormsFilamentPlugin.php`.
- `packages/extensions`: `Filament/ExtensionsPage.php`, `ExtensionsFilamentPlugin.php`.
- `packages/chat`: `Filament/ChatSpacesPage.php`, `ChatFilamentPlugin.php`.
- `packages/storefront`: **`Filament/CatalogPage.php` + `Filament/StoreCatalogPage.php` И `Filament/StoreOrdersPage.php` + `Filament/Orders/OrderListPage.php`** — дублирующиеся страницы прямо внутри одного пакета!

**Главная боль:** нет единой навигационной структуры, нет централизованного экрана настроек, нет переключения сайта/локали как первоклассного UX, нет глобальной командной палитры, `azguard/filament` и `packman/panels` не раскрыты, а рядом с Filament живут отдельные Blade-контроллеры в `app/Bridge/Admin/` и `app/Publication/`.

## 4. Мировые системы и ориентиры для глубокого сравнения

1. **Craft CMS 5 Control Panel** — эталон спокойной, продуманной, дорогой на вид админки (`Dashboard`, `Entries`, `Globals`, `Categories`, `Assets`, `Users`, `Utilities`, `Settings`, `Plugin Store`).
2. **Statamic 5 Control Panel** — безупречная ясность левого меню (`Collections`, `Navigation`, `Taxonomies`, `Assets`, `Globals`, `Forms`, `Blueprints`, `Users`, `Tools`, `Settings`).
3. **Directus Data Studio** — удобство таблиц, сохранённых пресетов фильтров (bookmarks/saved views!), боковой инспектор, чистые empty states.
4. **Shopify Admin** — эталон коммерческой эргономики (`Home`, `Orders`, `Products`, `Customers`, `Content`, `Analytics`, `Marketing`, `Sales Channels`, `Apps`, `Settings` + мощный `Cmd+K` поиск и индикация черновик/опубликовано).
5. **Shopware 6 Admin** и **1С-Битрикс** — уроки перегрузки меню (как НЕ утопить редактора в 60 пунктах и как прятать инженерные разделы в «Настройки / Разработчику»).
6. **Filament 5 (best practices)** — нативные фичи (`Clusters`, `Navigation Groups`, `Panel Topbar/RenderHooks`, `Global Search`, `Action Modals`, `Saved Views`, `Multi-Tenancy/Switcher`, `Schemas/Forms/Tables`, `SPA mode`).

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Полная карта информационной архитектуры и меню (IA)
Спроектируй финальное дерево бокового меню и topbar (с чётким разделением: **что видит Контент-редактор**, **что видит Менеджер магазина**, **что видит Администратор/Владелец**, **что видит Разработчик**!).
Обязательно покрой:
- Верхнюю панель (`Site switcher`, `Locale switcher`, индикатор несохранённых/неопубликованных изменений с кнопкой «Публикация (N)», `Cmd+K` глобальный поиск, уведомления `corex/notifications`, профиль).
- Группы меню для чистого `FlexCMS` + куда красиво встают опциональные модули `FlexStore` (магазин), `Forms` (заявки), `Chat`, `Extensions` (расширения), `System / Developer` (`Doctor`, `Schema`, `Jobs/Webhooks`, `Audit`, `AI/MCP`, `Update`).
- Реши вопрос с дублями в `storefront` (`CatalogPage` vs `StoreCatalogPage`, `StoreOrdersPage` vs `OrderListPage`) и отдельными страницами `app/Bridge/Admin` + `app/Publication/PublicationPanel.php`.

### 5.2. Контракт вклада модуля в админку через `Packman\Panels` + `Packman\Filament`
Покажи, как любой модуль (и встроенный, и студийный) декларативно добавляет в единую панель:
- Ресурсы / страницы / кластеры / виджеты дашборда.
- **Вкладки в Единый центр настроек** (не 10 отдельных страниц настроек в меню!).
- **Секции/слоты** (например, вкладка «SEO» или «Связанные товары» на странице редактирования!).
- **Сохранённые виды/фильтры** (`packman/panels` `SavedViews`).
- **Видимость по правам и активному сайту** (автоматически через `azguard/filament`, без `CmsFilamentSurfaceGate` и ручных `if`).
Приложи короткий PHP 8.5 эскиз контракта/класса.

### 5.3. UX-чертежи 5 ключевых экранов коммерческого уровня
Для каждого экрана опиши компоновку (ASCII-схема / структура блоков), главные действия, состояния загрузки/ошибки/пустоты (empty state) и что делает его «ощущением дорогого продукта»:
1. **Dashboard** (роль-зависимый: задачи редактора/заявки/неопубликованные правки vs заказы магазина vs здоровье системы).
2. **Content & Page Workspace** (дерево/список страниц + редактор с предпросмотром + явное состояние Draft/Published/Modified + история ревизий).
3. **Unified Settings Center** (как в Craft/Shopify — единая сетка карточек/вкладок настроек от всех включённых модулей).
4. **Media Library** (сетка/таблица, папки, поиск по использованию, боковой инспектор с фокальной точкой и SEO).
5. **Modules, Extensions & System Doctor** (установленные модули, вкл/выкл, обновления, лицензия, диагностика БД/очередей/вебхуков/схемы).

### 5.4. Гайд по UX-стандартам и визуальной цельности (RU/EN)
Чёткие правила для всех модулей платформы (дизайн-контракт UI):
- Именование пунктов меню, кнопок (глаголы в инфинитиве или краткие команды), статусов (единая цветовая семантика: `Draft`, `In Review`, `Published`, `Scheduled`, `Archived`, `Disabled`, `Error`).
- Единые паттерны `Empty states`, подтверждения опасных действий (с показом масштаба: «затронет 14 страниц»), оптимистической блокировки при одновременном редактировании, клавиатурной навигации.
- Единый визуальный стиль с помощью `@themeply/css` / Tailwind-темы Filament 5.

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Простой сайт-визитка без магазина, чата и мультисайта:** админка не должна показывать пустые группы меню, `Site switcher` или лишние технические разделы.
2. **Агентство ведёт 12 сайтов на 3 языках:** редактор переключает сайт в topbar — что происходит с текущей открытой страницей, фильтрами, уведомлениями и несохранённым черновиком?
3. **Устанавливается новый модуль `FlexStore` (или сторонний модуль студии):** где появляются его пункты меню, вкладка настроек, права в `AzGuard` и виджет на дашборде без правок хост-приложения?
4. **Два редактора открыли одну и ту же страницу:** как в UI показать предупреждение и дать безопасно сравнить/сохранить изменения?
5. **Пакетная публикация («У вас 7 неопубликованных изменений»):** как редактор в 2 клика просматривает diff/масштаб и атомарно публикует новое поколение сайта?
6. **Ошибка в одном виджете дашборда или стороннем расширении:** как изолировать сбой в одной карточке, не превращая всю админку в 500 Internal Server Error?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** сколько отдельных Filament-панелей нам реально нужно — **одна** адаптивная панель для всех ролей (`/admin`) или разные панели (`/admin`, `/system`, `/studio`, `/account`)? Обоснуй плюсы и минусы (особенно в контексте `AzGuard`, `Shopware` и `Filament 5`).
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, переписывать всю админку на кастомный React/Vue SPA вместо того, чтобы выжать 100% из Filament 5 + Livewire 4).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на официальную документацию Filament 5 / Craft / Statamic / Directus / Shopify с версиями.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R11.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A11-1 и A11-2 (резюме)`
2. `## 2. Уроки UX из Craft, Statamic, Directus, Shopify, Shopware и Битрикса`
3. `## 3. Информационная архитектура, контракт Packman Panels и 5 экранов (артефакты 5.1–5.4)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Одна адаптивная панель vs несколько Filament-панелей`
6. `## 6. План очистки app/Bridge/Admin и storefront + связи с R03, R08, R09, R10`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, ASCII-макеты, короткие PHP-эскизы и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
