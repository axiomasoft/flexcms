# R06. Глубокий разбор корпоративных CMS+Commerce систем: 1С-Битрикс D7, Magento 2, Shopware 6, Sylius, Pimcore

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции enterprise-архитектора e-commerce и CMS-платформ. Владелец нашего проекта хочет, чтобы система ощущалась такой же **цельной, монолитно-упорядоченной и студийно-понятной, как 1С-Битрикс**, но при этом была построена на современном чистом стеке (**PHP 8.5 / Laravel 13 / Filament 5 / PostgreSQL 17**) и перенимала архитектурную зрелость **Magento 2, Shopware 6, Sylius и Pimcore** без их ошибок. Реализацию не начинай.

- **A06-1.** За счёт каких архитектурных механизмов **1С-Битрикс (D7), Magento 2, Shopware 6, Sylius и Pimcore** создают ощущение единой корпоративной экосистемы (CMS + E-Commerce + модули + кастомизация студией), и где проходит идеальная граница между **`FlexCMS`** и опциональным **`FlexStore` / `Commerz`**?
- **A06-2.** Как забрать прозрачность и практичность Битрикса + чистоту Shopware 6 / Sylius + расширяемость Magento 2, но полностью избежать **over-engineering Magento 2** и **архитектурного хаоса легаси-Битрикса**?

**Границы со смежными исследованиями.** `R05` разбирает контентные PHP/Laravel CMS (October, Statamic, Craft, Drupal, TYPO3, WordPress); `R07` — современные headless-платформы. В отличие от старых `DR-01` (продуктовый спрос РФ) и `DR-17` (минимум первого заказа), здесь проводится **глубокий сравнительный teardown архитектуры 5 корпоративных CMS+Commerce экосистем**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для глубокого изучения публичной документации и архитектурных разборов 1С-Битрикс, Magento 2, Shopware 6, Sylius и Pimcore.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS → FlexStore`

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17, Blade, Tailwind / `@themeply/css`.
- **Поставка:** чистые namespace `CoreX\...`, `FlexCMS\...`, `FlexStore\...`, физическое вендорирование приватных репозиториев в `extra/vendors/` (без Packagist и CI-токенов), скачивание установщиком с нашего сервера.
- **Уровень 1 — `CoreX` (23 пакета):** ядро (`core`), `access`, `tenancy`, `operations`, `custom-fields`, `media`, `intl` (локали, `brick/money`, валюты), `search`, `import-export`, `notifications`, `webhooks`, `scheduler`, `recurrence`, `tasks`, `workflow`, `tools`, интеграции. Вендорит `packman`, `azguard`, `vaulter`, `chatom`, `tenant`.
- **Уровень 2 — `FlexCMS` (11 пакетов):** `sites`, `content`, `publication`, `render`, `media-publication`, `forms`, `extensions`, `delivery`, `storefront`, `chat`, `studio-pickup`.
- **Коммерческий движок `extra/vendors/commerz` (11 подпакетов):**
  - *Подключены в `FlexStore` (`packages/storefront`, 52 файла):* `core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales` (6 пакетов).
  - *Лежат в резерве, ещё не подключены:* `b2b`, `promotions`, `stored-value`, `subscriptions`, `full` (5 пакетов).
- **Текущая боль в `packages/storefront`:**
  - В админке дублируются страницы (`Filament/CatalogPage.php` + `Filament/StoreCatalogPage.php`, `Filament/StoreOrdersPage.php` + `Filament/Orders/OrderListPage.php`).
  - Регистрация идёт через `Plugins/StorefrontPlugin.php`, тогда как остальные модули `FlexCMS` используют `*Module extends ModuleDefinition`.
  - Появился собственный `Events/OutboxDispatcher.php` + `CurlExchangeTransport.php` мимо `corex/webhooks` и `CoreX\Messaging\Outbox`.
  - Смесь демо-логики (`SeedDemo`), адаптеров Commerz, публикационных проекторов (`OfferGrid*`) и витрины.
  - Рядом с ядром лежит демо-пакет `packages/studio-pickup` (пункты самовывоза), логически пересекающийся с `commerz/shipping`.

## 4. Пять платформ для глубокого архитектурного разбора (все обязательны!)

1. **1С-Битрикс: Управление сайтом (ядро + D7)** — как работают `Main`, `IBlock` / `HighloadBlock`, `Catalog`, `Sale` (D7: `Order`, `Basket`, `Shipment`, `Payment`), `Компоненты 2.0`, комплексные компоненты, папка `/local/`, `Bitrix\Main\EventManager`, система модулей и `SiteUpdate`. **Разбери честно:** почему студиям и бизнесу Битрикс *ощущается цельным*, и какие 10 его технических грехов (двойная жизнь legacy/D7, глобальное состояние, магия `$arResult`/`result_modifier.php`, хрупкий EAV, дорогое обновление кастома, проблемы Git/CI и т. д.) привели к огромному техдолгу.
2. **Magento 2 (Adobe Commerce)** — модульная архитектура (`registration.php`, `etc/module.xml`), **Service Contracts** (`Api/` + `Api/Data/`), **DI & Plugins (Interceptors: before/around/after)**, декларативная схема **`db_schema.xml`**, иерархия `Website → Store → Store View`, `EAV` vs flat-таблицы, `UI Components` (XML), `Page Builder`. **Разбери честно:** где золотые идеи Magento 2 (Service Contracts, Store hierarchy, `db_schema.xml`), а где катастрофический over-engineering (XML-ад, кодогенерация, медленный DI/bootstrap, around-плагины, невозможность простого онбординга).
3. **Shopware 6** — возможно, ближайший к нам по духу современный аналог! `DAL` (Data Abstraction Layer), `Rule Builder` и `Flow Builder`, **`Shopping Experiences` (CMS-движок внутри коммерции)**, `Plugins` (PHP) vs **`Apps` (безопасные декларативные расширения)**, `Store API` vs `Admin API`, `Sales Channels` (сайт, B2B, мобильное приложение, маркетплейс из одного каталога!), гибкая система переопределения Twig-шаблонов и SCSS.
4. **Sylius (1.x/2.x на Symfony)** — эталон чистоты PHP-коммерции: компонентная архитектура (каждый домен — чистый decoupled пакет), `ResourceBundle`, `GridBundle`, `StateMachine` (Winzou/Symfony Workflow), `Plugin`-система для студий, кастомизация через стандартный DI и шаблоны без хаков ядра.
5. **Pimcore (11.x)** — уникальный опыт объединения **CMS + DAM + MDM/PIM + E-Commerce** в одной корпоративной платформе (`Data Objects` с генерацией классов и физическими таблицами, `Assets/DAM`, `Documents`, `Perspectives`). Что блестяще удалось, а где цена монолита становится чрезмерной?

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Сравнительная таблица 5 платформ
Сравни по 10 осям: (1) Модульность и единый стандарт кода; (2) Кастомизация студией без правки ядра; (3) Переопределение шаблонов и дизайн-слоя; (4) Граница CMS ↔ Commerce; (5) Иерархия сайтов/магазинов/каналов/валют; (6) Схема БД и пользовательские поля; (7) Автоматизации/правила/события; (8) Кривая обучения нового разработчика; (9) Производительность и операционная сложность; (10) Монетизация/маркетплейс/обновления.

### 5.2. Детальный разбор феномена Битрикса: «Понятность с первого взгляда» vs 10 фатальных ошибок
Составь две чёткие колонки/таблицы:
- **8 причин, почему Битрикс ощущается цельным и удобным для студий** — и как воспроизвести *каждое* из этих ощущений в `FlexCMS` **на современном Laravel 13 + PHP 8.5 + Git-friendly архитектуре**.
- **10 фатальных ошибок Битрикса** — и конкретный архитектурный запрет в `FlexCMS`, который навсегда их исключает.

### 5.3. Баланс расширения: Magento 2 vs Shopware 6 vs Sylius
Сравни 4 способа дать студии менять логику коммерции без правки `vendor/`:
- `Events / Listeners` (синхронные + Outbox)
- `Strategy / Pipeline / Decorators` (как `QuoteStage` / `SellableProvider` в `Commerz` или Symfony DI decoration)
- `Interceptors / Around-Plugins` (Magento 2)
- `Declarative Rules / Flows / Apps` (Shopware 6)

Чётко укажи, **какую комбинацию выбрать для `FlexCMS + FlexStore + Commerz`** и что категорически запретить (обоснуй ценой отладки и обновления!).

### 5.4. Целевая архитектура связки `CoreX + FlexCMS + FlexStore (Commerz)`
Спроектируй:
- Как должна выглядеть идеальная структура пакета `FlexStore` (устраняя дубли `CatalogPage`/`StoreCatalogPage`, самодельный `CurlExchangeTransport` и разрозненность).
- Как подключаются опциональные 5 пакетов `Commerz` (`promotions`, `b2b`, `subscriptions`, `stored-value`, `full`) — отдельными модулями-расширениями `FlexStore` (аналог Shopware/Sylius) или профилями?
- Как встраиваются общие с CMS сущности: `Catalog` URL (совместно с `FlexCMS` маршрутизацией), `Product Media` (через единый `Media/DAM`), `OfferGrid` / `Product` блоки на контентных страницах (в духе Shopware Shopping Experiences), `PickupPoints` (единый источник правды с `commerz/shipping`, без конфликта с `studio-pickup`), `Search` (единый `corex/search`), `Multi-currency/Locale` (`corex/intl`), `Sales Channels` (`site` vs `channel`).

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Магазин продаёт одновременно на сайте, в Telegram-мини-приложении и в мобильном приложении** (урок Shopware Sales Channels + Magento Store Hierarchy).
2. **Студия меняет расчёт доставки/скидки для одного клиента** — как через 6 месяцев безболезненно обновить `Commerz` и `FlexStore` (урок Magento pluginhell vs Sylius/DI decoration)?
3. **Каталог на 100 000 товаров с 50 свойствами и торговыми предложениями (SKU)** (урок Битрикс ИБ/SKU + Magento EAV vs Pimcore/Shopware).
4. **Контент-менеджер собирает промо-лендинг из маркетинговых блоков и живых карточек товаров** (урок Shopware Shopping Experiences).
5. **Подключение B2B-модуля и подписок** для одного из клиентов — как `FlexCMS` и базовый `FlexStore` остаются чистыми для обычного магазина?
6. **Перенос старого интернет-магазина с 1С-Битрикс на `FlexStore`:** какие структурные решения нужно заложить сейчас, чтобы миграция каталога, URL, свойств, цен, пользователей и истории заказов была предсказуемой?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** не окажется ли, что модель «отдельный `FlexStore` поверх `FlexCMS`» проигрывает «чистому headless-магазину `Commerz` без CMS» (как Sylius/Medusa)? Определи чёткий момент, когда `Commerz` должен уметь работать без `FlexCMS`!
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, перенос XML-конфигов, кодогенерации интерцепторов Magento 2 или универсального EAV-движка в `FlexStore`).
- Используй метки `[VERIFIED]` (с прямой ссылкой, версией и датой), `[LOCAL]`, `[PROPOSED]`, `[ASSUMPTION]`. Не приписывай себе чтение закрытого кода `Commerz`.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R06.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A06-1 и A06-2 (резюме)`
2. `## 2. Сравнительная таблица 5 платформ`
3. `## 3. Феномен Битрикса, баланс расширяемости и архитектура FlexStore (артефакты 5.2–5.4)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Граница «Commerz с FlexCMS vs Commerz без FlexCMS»`
6. `## 6. Что изменить в FlexCMS / FlexStore и связи с R01, R03, R08, R10, R12`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, короткие примеры кода и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
