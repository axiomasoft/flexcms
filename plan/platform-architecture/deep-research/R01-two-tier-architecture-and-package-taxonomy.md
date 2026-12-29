# R01. Двухуровневая архитектура и утилитарная таксономия пакетов CoreX и FlexCMS

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции главного архитектора модульных PHP-платформ и коммерческих CMS. Результат будет использован для проектирования целевой структуры двух репозиториев — `CoreX` (универсальное ядро приложений) и `FlexCMS` (система управления сайтами поверх `CoreX`) — **с нуля по принципу «неприкосновенного кода нет»**. Реализацию не начинай, нужен исчерпывающий архитектурный проект.

- **A01-1.** Где должна проходить кристально чёткая граница ответственности между Уровнем 1 (`CoreX` — универсальное ядро приложений), Уровнем 2 (`FlexCMS` — платформа сайтов и контента) и Уровнем 3 (прикладные решения: `FlexStore`, `Chat`, студийные модули)?
- **A01-2.** Как переименовать, объединить, разделить или удалить текущие **23 пакета `CoreX`** и **11 пакетов `FlexCMS`** (плюс `app/Bridge`, `app/Publication` и `installer/`), чтобы **каждый** пакет имел одно утилитарное, мгновенно понятное имя и единственную зону ответственности?

**Границы со смежными исследованиями.** `R02` отвечает за единый словарь терминов и структуру внутри одного пакета; `R03` — за единый Module & Extension SDK поверх `Packman`; `R04` — за задействование сервисов `CoreX` и единый API; `R12` — за физическое вендорирование `extra/vendors/`, установщик и цикл обновлений. В отличие от старого исследования `DR-03` (которое рассматривало лишь сближение с отдельной CRM), здесь проектируется **вся карта пакетов коммерческой платформы `CoreX → FlexCMS`**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код по случайным одноимённым репозиториям. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичных мировых CMS, фреймворков, стандартов и архитектурных практик.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Технологический стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17, Blade, Tailwind / `@themeply/css`.
- **Новая стратегия поставки:** никаких `AxiomaStudio` в именах или namespace, никаких публикаций `axiomasoft/*` на Packagist. Чистые namespace: `CoreX\...` и `FlexCMS\...`. Приватные базовые библиотеки физически клонируются по тегам в `corex/extra/vendors/` (чтобы не зависеть от CI-токенов); сам `CoreX` физически вшивается в `flexcms/extra/corex/`, а `commerz` и `themeply` лежат в `flexcms/extra/vendors/`. Конечный продукт скачивается установщиком с нашего сервера.
- **Главная боль владельца:** технически система работает, но **ощущается как разрозненный набор пакетов**, а не как монолитный, продуманный коммерческий продукт (как 1С-Битрикс, Craft CMS или Shopware 6), где по одному виду дерева папок ясно, что где лежит и как расширяется.
- **Принцип работы:** мы исходим из того, что **неприкосновенного кода нет** — можно менять имена, объединять, дробить и переносить что угодно ради идеальной архитектуры, сохраняя сильные инженерные находки (`Packman`, `AzGuard`, `Vaulter`, `Chatom`, `Tenant`, `Commerz`, RFC 9457, `#[Api]`/`#[Spi]`/`#[Internal]`, PostgreSQL-строгость).

### 3.2. Фактическая структура пакетов и конкретные проблемы границ

**Уровень 1 — `CoreX` (`corex/monorepo`, 23 пакета в `packages/`):**
- *Foundation (1):* `core` (`CoreX\`, 311 файлов: `Audit`, `Config`, `Context`, `Data`, `Database`, `Departments`, `Errors`, `Features`, `Foundation`, `Invocation`, `Messaging`, `Observability`, `Scheduling`, `Settings`, `Storage`, `Time`, фасад `CoreX`).
- *Capabilities (15):*
  - `access` (`CoreX\Access\`, 56 файлов — RBAC/ACL, видимость записей, матрицы ролей поверх `azguard/core`)
  - `tenancy` (`CoreX\Tenancy\`, 212 файлов — account/workspace/domain trust/provisioning/impersonation поверх `tenant/core`)
  - `operations` (`CoreX\Operations\`, 205 файлов — диспетчер операций, валидация, идемпотентность, bulk, cost, OpenAPI, версионирование)
  - `custom-fields` (`CoreX\CustomFields\`, 95 файлов — версионируемые схемы полей и JSONB-значения в PG)
  - `media` (`CoreX\Media\`, 49 файлов — приватные медиа, конверсии, вложения поверх `vaulter/core` + `vaulter/media`)
  - `intl` (`CoreX\Intl\`, 82 файла — локали, деньги `brick/money`, курсы, территории, переводы)
  - `search` (`CoreX\Search\`, 103 файла — авторизованный поиск, проекции, поколения индексов в PG)
  - `import-export` (`CoreX\ImportExport\`, 55 файлов — потоковый CSV/NDJSON импорт/экспорт с квитанциями)
  - `notifications` (`CoreX\Notifications\`, 65 файлов — доставка, inbox, дайджесты, предпочтения)
  - `webhooks` (`CoreX\Webhooks\`, 50 файлов — подписки, подписи, ретраи, реплей)
  - `scheduler` (`CoreX\Scheduler\`, 15 файлов — одноразовое планирование)
  - `recurrence` (`CoreX\Recurrence\`, 20 файлов — RFC 5545 повторения)
  - `tasks` (`CoreX\Tasks\`, 95 файлов — проекты, этапы, спринты, задачи, учёт времени)
  - `workflow` (`CoreX\Workflow\`, 30 файлов — движок бизнес-процессов)
  - `tools` (`CoreX\Tools\`, 29 файлов — контролируемый runtime инструментов для AI/MCP поверх `corex/operations`)
- *Integrations (7):* `panels` (5 файлов — мост `CoreX` ↔ `packman/panels`), `chat` (7 файлов — мост `CoreX` ↔ полная линейка `chatom/*`), `recurring-tasks` (21 файл), `tasks-workflow` (9 файлов), `search-custom-fields` (6 файлов), `search-intl` (9 файлов), `search-meilisearch` (12 файлов).

**Вендоренные фундаменты в `corex/extra/vendors/` (5 репозиториев, 25 подпакетов):**
- `packman` (8: `core`, `modules`, `plugins`, `schema`, `panels`, `filament`, `devtools`, `testkit`)
- `azguard` (4: `core`, `filament`, `scopes`, `audit`)
- `vaulter` (2 — базовая версия: `core`, `media`)
- `chatom` (7 — полная линейка: `core`, `attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit`)
- `tenant` (4: `core`, `laravel`, `panels`, `postgres`)

**Уровень 2 — `FlexCMS` (`flexcms/monorepo`, 11 пакетов в `packages/` + хост-слой):**
1. `sites` (`flexcms/sites`, 61 файл) — сайты, `SiteScope`, `SiteUser`, `EditorialAccess`, `SiteSettingsRepository`, `AdminPanelPluginRegistry`, `CmsFilamentSurfaceGate`, `ModulePermissionContributor`, `Queue/*`, `Installation/*`.
2. `content` (`flexcms/content`, 81 файл) — страницы, меню, общие секции, черновики/ревизии, 16 встроенных блоков, `Editing/*`, `Preview/*`, плюс `Migration/SiteBundleExporter` и `SiteBundleImporter`.
3. `publication` (`flexcms/publication`, 76 файлов) — атомарные поколения публикаций, маршруты, редиректы, SEO (`SitemapGenerator`, `RobotsGenerator`), `Http/V1/PageMapper`, кэш, 6 отдельных реестров.
4. `render` (`flexcms/render`, 36 файлов) — компиляция блоков, темы и переопределения, сборка ассетов, `SafeRichTextRenderer`, `BlockDataSourceRegistry`.
5. `media-publication` (`flexcms/media-publication`, 33 файла) — публикация производных изображений и отзыв прав поверх `corex/media`.
6. `forms` (`flexcms/forms`, 13 файлов) — формы, заявки, `InboxPage`, блок `Contact`.
7. `extensions` (`flexcms/extensions`, 23 файла) — декларативные расширения, `DeclarativeBlockModule`, `CompositeModuleDiscovery`, блок `Notice`, `ExtensionsPage`.
8. `delivery` (`flexcms/delivery`, 128 файлов) — монолитный «мешок» из 5 доменов: `Trust/`, `Installation/`, `Schema/`, `Recovery/`, `Release/`.
9. `storefront` (`flexstore/storefront`, 52 файла) — опциональная витрина поверх 6 пакетов `extra/vendors/commerz` (`core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales` из 11 пакетов Commerz), корзина/чекаут/заказы, блок `OfferGrid`, свой `Events/OutboxDispatcher` + `CurlExchangeTransport`.
10. `chat` (`flexcms/chat`, 10 файлов) — сайт-чат поверх `corex/chat` и `chatom/*`, блок `ChatWidget`.
11. `studio-pickup` (`studio/pickup`, 48 файлов) — демо-пакет пунктов самовывоза прямо в `packages/`, внутри которого «заперт» ценный движок code-first типов контента (`Types/*`, `Schema/CompilePickupType`, `FormProposal`, `ProposalDiffBuilder`, `ProposalPhpAstVerifier`, `Generated/*`).

**Хост-слой FlexCMS:** `app/Bridge/Boot/` (6 файлов), `app/Bridge/Admin/` (8 файлов), `app/Providers/PublicationBindings.php` (164 строки ручного клея между `Publication`, `MediaPublication`, `Extensions`, `Delivery`, `StudioPickup`), `app/Publication/` (14 файлов адаптеров), `app/Filament/` (Dashboard), `installer/` (19 файлов загрузчика, дублирует смыслы с `delivery/Installation` и `delivery/Trust`), `profiles/` (`cms`, `store`, `studio`), `themes/` (`agency`, `showcase`), `extra/corex/`, `extra/vendors/{commerz,themeply}`.

**Конкретные проблемы, которые раздражают и мешают ощущать систему цельной:**
- FlexCMS напрямую использует лишь **5 из 23** пакетов CoreX (`core`, `access`, `panels`, `media`, `chat`).
- Невнятные имена (`media-publication`), демо-пакет в ядре (`studio-pickup`), 128-файловый «мешок» (`delivery`).
- Искусственный четверной разрыв `sites` / `content` / `publication` / `render`, требующий ручного клея в `app/Providers/PublicationBindings.php`.
- В `CoreX` смешаны инфраструктурные примитивы (`core`, `access`, `operations`, `search`, `media`) и бизнес-модули (`tasks`, `recurring-tasks`, `tasks-workflow`, а также `Departments` внутри `corex/core`).

## 4. Мировые системы и ориентиры для глубокого сравнения

Изучи реальную пакетную и модульную таксономию (включая плюсы и ошибки дробления/укрупнения):
1. **1С-Битрикс (D7)** — разделение `main`, `iblock`, `highloadblock`, `fileman`, `search`, `form`, `sale`, `catalog`, `currency` и папка `/local/`.
2. **Shopware 6 Platform** — структура `Core/` (`Framework`, `Content`, `Checkout`, `System`), `Administration`, `Storefront`.
3. **Symfony / Sylius** — как отличать reusable components, domain bundles и host application, не создавая микропакетный ад.
4. **Craft CMS** — монолитное ядро + чёткие элементы + отдельный `Commerce` + плагины.
5. **October CMS / Winter CMS** — модули ядра (`system`, `backend`, `cms`, `media`, `editor`, `tailor`) vs плагины.
6. **Orchard Core (.NET)** — как многослойный модульный фреймворк отделяет `Framework` от `CMS Core` и прикладных решений.

Для каждого ориентира покажи: уровень гранулярности (число пакетов/модулей), принцип именования, правило зависимостей и одну главную ошибку, которую нам нельзя повторить.

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Идеальная карта пакетов `CoreX` и `FlexCMS`
Дай целевую таблицу всех пакетов по уровням:
- Уровень 0 (`extra/vendors/*` внутри CoreX)
- Уровень 1 (`CoreX` — раздели на Core Kernel / Core Capabilities / Core Integrations / что вынести из CoreX)
- Уровень 2 (`FlexCMS` — ядро CMS и опциональные официальные модули CMS)
- Уровень 3 (Прикладные продукты: `FlexStore`, `Chat` и т. д., плюс где должны жить студийные/демо-модули вместо `packages/`)

Для каждого пакета укажи: имя папки, Composer-имя, PSR-4 namespace, префикс таблиц БД (2–4 символа, без коллизий!), одно предложение ответственности и обязательность (`always` / `profile` / `optional`).

### 5.2. Полная таблица трансформации «Было → Стало»
Пройдись **по всем 23 пакетам CoreX + всем 11 пакетам FlexCMS + `app/Bridge` + `app/Publication` + `app/Providers/PublicationBindings.php` + `installer/`** и для каждого укажи действие: `Оставить`, `Переименовать`, `Объединить в ...`, `Разделить на ...`, `Перенести на уровень ...`, `Вынести в demo/examples`, `Удалить`.

### 5.3. Строгий граф зависимостей (DAG) и матрица запретов
Приведи текстовую Mermaid-диаграмму (`flowchart TD`) целевого графа зависимостей между уровнями и пакетами, а также таблицу запрещённых обратных импортов (правила для `Deptrac` / `composer-dependency-analyser` / архитектурных тестов).

### 5.4. Правило-фильтр «Куда класть новую возможность»
Составь практический чек-лист (дерево решений из 5–7 вопросов): если завтра появляется новая фича (например, блог, опрос, мультивалютность, SEO-аудит, CRM-интеграция, B2B-прайсы, AI-агент, модуль клиента) — как без споров определить, куда она идёт: в vendored-библиотеку, `CoreX`, `FlexCMS`, `FlexStore` или проектный модуль студии.

## 6. Граничные случаи и проверка целостности (6 сценариев)

Разбери каждый сценарий на предложенной таксономии:
1. Чистая установка **FlexCMS без магазина и без чата** — какие пакеты реально загружаются и какой минимальный вес ядра?
2. **Будущий не-CMS продукт** (например, внутренний портал, CRM или ERP) ставит `CoreX` — попадает ли туда хоть один веб-сайтовый или CMS-концепт?
3. **Магазин `FlexStore` на базе `FlexCMS`** — как подключить оставшиеся 5 пакетов `Commerz` (`promotions`, `b2b`, `subscriptions`, `stored-value`, `full`), не раздувая базовую CMS?
4. **Демо-пакет уровня `studio-pickup`** — где он живёт в репозитории, чтобы клиенты/студии учились на нём, но он не засорял `packages/` и prod-сборку?
5. **Переусложнённый пакет вроде `search-custom-fields` (6 файлов) или `panels` (5 файлов)** — когда оправдан отдельный микропакет-мост, а когда это вредная фрагментация?
6. **Добавление новой возможности в `CoreX`**, которая ранее была «локальной» в `FlexCMS` (например, `custom-fields` или `redirects`) — каков путь миграции без циклических зависимостей?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь свою главную гипотезу:** не превращается ли укрупнение пакетов в новый «божественный монолит» (`God package`)? И наоборот — не превращается ли дробление в «ад 40 полупустых пакетов»? Найди точный баланс (оптимальный диапазон числа пакетов для `CoreX` и `FlexCMS`).
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, искусственный split-repo каждого пакета до появления внешних пользователей).
- Используй метки `[LOCAL]` (факты из раздела 3), `[VERIFIED]` (подтверждённые факты о мировых CMS со ссылкой, версией и датой), `[PROPOSED]` (твоё проектное решение), `[ASSUMPTION]` (допущение).
- Не выдумывай несуществующие файлы в наших проектах и не приписывай себе чтение закрытого кода.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R01.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A01-1 и A01-2 (резюме в двух абзацах)`
2. `## 2. Сравнение таксономий мировых платформ`
3. `## 3. Целевая архитектура и четыре артефакта`
4. `## 4. Шесть граничных случаев`
5. `## 5. Проверка баланса (микропакеты vs монолит)`
6. `## 6. Порядок реорганизации и зависимости со смежными R02–R12`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, короткие примеры деревьев каталогов и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
