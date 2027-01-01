# Справочник пакетов FlexCMS

Выберите задачу по схеме или перейдите к [списку по слоям](#пакеты-по-слоям). В каждой карточке есть пример вызова, разбор ошибки, ориентиры для оценки затрат и ссылки на реализацию и тесты. Названия классов, событий и прав приведены в написании из кода.

## С чего начать

```mermaid
flowchart LR
    subgraph Request["Публичный запрос"]
        direction LR
        R["runtime · приложение"] --> S["site · сайт"]
        S --> P["publication · релиз"]
        P --> V["render · HTML"]
    end
    subgraph Editing["Работа редактора"]
        direction LR
        B["blocks · состав страницы"] --> C["content · черновик и ревизия"]
        C --> P
        D["dam · оригинал"] --> M["media · размещение"]
        M --> P
    end
    subgraph Actions["Вызов операции"]
        direction LR
        T["tools · MCP"] --> O["operations · диспетчер"]
        O --> A["access · решение о доступе"]
        O --> W["wire · другой узел"]
    end
    P --> X["outbox · доставка события"]
    X --> I["search · индекс"]
```

Стрелки показывают, где искать следующий этап сценария. Прямые зависимости Composer и обратные связи перечислены в карточках.

- **Изменить редактор.** [Panels](panels.md) описывает пункты меню и слоты, [Admin Kit](admin-kit.md) выводит поля, [Content](content.md) сохраняет документ. Для метаданных см. [SEO](seo.md).
- **Разобрать отказ.** Сверьте [субъект доступа](identity.md), [рабочее пространство](tenancy.md), [область запроса](foundation.md), [сайт](site.md) и [право на запись](access.md). У агента есть дополнительная [политика MCP](tools.md).
- **Проследить заявку.** [Forms](forms.md) принимает данные, [Outbox](outbox.md) фиксирует событие, [Notifications](notifications.md) и [Webhooks](webhooks.md) доставляют сообщения. Для отложенной работы см. [Scheduler](scheduler.md).
- **Спланировать установку.** Начните с [Trust](trust.md) и [Setup](setup.md), затем проверьте [Schema](schema.md) и [System](system.md). Для восстановления используйте [регламент](../operations/RECOVERY-AND-RELEASE.md).

## Как читать карточки

| Термин | Что проверить |
| --- | --- |
| Package · пакет | Каталог с `composer.json`. Поля `layer` и `kind` задают слой и вид. |
| Module · модуль | Класс в `extra.packman.module`. Фасеты `With*` объявляют возможности. У пакета с `kind=module` отдельного класса может не быть. |
| Contract · контракт | Интерфейс или объявленная точка расширения. Уточните назначение по `Api`, `Spi` и типам в исходнике. Импорт чужого `Internal` запрещён. |
| Scope · область | Граница данных. Учитывайте установку, приложение, арендатора, тип и идентификатор области. |
| Principal · субъект | Тот, от чьего имени выполняется действие. Для проверки конкретной записи нужны и субъект, и сама запись. |
| Writer · владелец записи | Пакет с правом изменять таблицу. Для записи из другого пакета используйте контракт владельца. |

В примерах PHP переменные означают уже полученные зависимости, проверенный контекст и входные DTO. Ссылка над фрагментом ведёт к сигнатуре. Стоимость описана качественно. Для чисел нужны замеры на выбранной топологии и объёме данных.

## Что проверяется автоматически

[Генератор](../../tools/qa/package-reference.php) читает файлы без запуска приложения, миграций и запросов к БД. Из корня репозитория запустите первую команду для обновления или вторую для проверки без записи.

```sh
scripts/run-qa.sh exec php tools/qa/package-reference.php
scripts/run-qa.sh exec php tools/qa/package-reference.php --check
```

Обновляйте вручную разделы вне маркеров `package-reference:start` и `package-reference:end`. Для нового пакета создайте `docs/packages/<имя>.md` по соседнему образцу, оставьте ровно один заголовок первого уровня и оба маркера. При удалении пакета уберите и его карточку. Проверка сверяет автосекции, состав карточек, пути локальных ссылок и синтаксис PHP-примеров. Семантику примеров и рекомендации проверяет автор изменения.

- Манифесты `core/*` и `packages/*` дают имена провайдеров, модулей, прямые зависимости `require` и их обратные связи в этих двух каталогах. Внешние библиотеки и `require-dev` в обратные связи не входят.
- По соглашениям исходников перечислены интерфейсы вне каталогов `Internal`, файлы `config/`, секции `ConfigSection`, команды с литералом `$signature`, блоки `blocks/*/Definition.php`, атрибуты `Operation`, `ExposeRest`, `ExposeMcp` и `RequiresPermission`. Пути REST даны без префикса хоста. Фасеты, права и объявления событий читаются из модуля. Файлы каталогов `Events` также могут содержать обработчики и контракты. Доступность во время выполнения зависит от сборки, маршрута и прав.
- В PHP-файлах `database/migrations/` учитываются имена таблиц из `->create('…')`, простого присваивания `$table` перед `->create($table, …)` и `CREATE TABLE`. Префикс модуля указан отдельно. Динамический SQL, подключённые схемы и изменение существующих таблиц проверяйте по ссылке на миграцию и плану схемы.
- Связанные тесты — файлы `*Test.php` внутри пакета и в корневом `tests/` с прямым `use` пространства имён пакета. Список помогает выбрать тесты, но не измеряет покрытие.

Знак «—» означает, что статический поиск не нашёл такого объявления. Подробнее об [архитектуре](../architecture/OVERVIEW.md) и [правилах безопасности](../architecture/INVARIANTS-AND-SECURITY.md).

<!-- package-reference:start -->

## Пакеты по слоям

### `foundation`

| Пакет | Назначение |
| --- | --- |
| [`core/foundation`](foundation.md) | Контекст исполнения и общие сервисы (Foundation) |
| [`core/kernel`](kernel.md) | Базовые типы и инварианты (Kernel) |
| [`core/outbox`](outbox.md) | Транзакционная доставка событий (Outbox) |
| [`core/schema`](schema.md) | Планирование и сверка схемы (Schema) |
| [`core/sdk`](sdk.md) | Декларации модулей и типы значений (SDK) |
| [`core/wire`](wire.md) | Подписанные вызовы между узлами (Wire RPC) |

### `platform`

| Пакет | Назначение |
| --- | --- |
| [`core/access`](access.md) | Разрешения и видимость записей (Authorization) |
| [`core/admin-kit`](admin-kit.md) | Компоненты панели управления (Admin Kit) |
| [`core/custom-fields`](custom-fields.md) | Версии схем и значения полей (Custom Fields) |
| [`core/dam`](dam.md) | Хранилище медиафайлов (Digital Asset Management) |
| [`core/extensions`](extensions.md) | Установка и активация дополнений (Extensions) |
| [`core/identity`](identity.md) | Сотрудники, клиенты и токены (Identity) |
| [`core/import-export`](import-export.md) | Пакетный обмен записями (Import and Export) |
| [`core/intl`](intl.md) | Локали, деньги и справочники (Internationalization) |
| [`core/notifications`](notifications.md) | Входящие сообщения и доставка (Notifications) |
| [`core/operations`](operations.md) | Выполнение операций (Operation Bus) |
| [`core/panels`](panels.md) | Навигация, слоты и поиск панели (Panels) |
| [`core/runtime`](runtime.md) | Запуск приложения и топология (Runtime) |
| [`core/scheduler`](scheduler.md) | Однократные отложенные задачи (Scheduler) |
| [`core/search`](search.md) | Поисковые проекции и индексы (Search) |
| [`core/setup`](setup.md) | Установка и привязка плана (Setup) |
| [`core/system`](system.md) | Состояние установки и восстановление (System) |
| [`core/tenancy`](tenancy.md) | Арендаторы и рабочие пространства (Tenancy) |
| [`core/testing`](testing.md) | Изоляция тестовых ресурсов (Testing) |
| [`core/tools`](tools.md) | Публикация инструментов для агентов (MCP Tools) |
| [`core/trust`](trust.md) | Доверие к дистрибутивам (Trust) |
| [`core/webhooks`](webhooks.md) | Исходящие уведомления по HTTP (Webhooks) |
| [`core/workflow`](workflow.md) | Согласование и выполнение процессов (Workflow) |

### `cms`

| Пакет | Назначение |
| --- | --- |
| [`packages/blocks`](blocks.md) | Определения блоков и шаблоны (Blocks) |
| [`packages/bundle`](bundle.md) | Перенос связанного сайта (SiteBundle) |
| [`packages/chat`](chat.md) | Каналы и сообщения сайта (Chat) |
| [`packages/content`](content.md) | Черновики, документы и ревизии (Content) |
| [`packages/forms`](forms.md) | Приём заявок и обратная связь (Forms) |
| [`packages/media`](media.md) | Размещение и выдача медиа (Media Delivery) |
| [`packages/publication`](publication.md) | Атомарный выпуск и маршруты (Publication) |
| [`packages/render`](render.md) | Сборка шаблонов и вывод HTML (Rendering) |
| [`packages/seo`](seo.md) | Метаданные ревизий и перенаправления (SEO) |
| [`packages/site`](site.md) | Привязка хоста и выбор сайта (Site) |

<!-- package-reference:end -->
