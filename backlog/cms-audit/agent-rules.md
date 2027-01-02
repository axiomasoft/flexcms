# Правила для агентов: готовые изменения

[Обзор](README.md) · [Архитектура](architecture.md) · [Повторное использование](reuse.md)

Это предложения. Действующие инструкции в ветке не менялись: решение о правилах принимает владелец. Переносить отдельным PR вместе с [reuse.md](reuse.md), его новое место: `docs/development/reuse.md`.

## Почему текущих правил не хватает

Корневой [AGENTS.md](../../AGENTS.md) уже требует найти владельца, сравнить удаление с переиспользованием и не добавлять абстракции про запас. Новых запретов не нужно. Не хватает трёх вещей:

1. **Поиск идёт по имени, а задача описана смыслом.** `tools/bin/ctx locate uuid` находит колонки миграций, `locate Uuid` находит класс. Чтобы найти владельца, нужно уже знать его имя.
2. **Поиск не отличает рабочий код от неподключённого.** `locate` одинаково показывает `WebhookFanout`, у которого нет источника, и живой `NotificationCenter`.
3. **Проверка достижимости пропускает главное.** Условия в `CompositionReachabilityArchTest` исключают публичные классы и внутренние реализации интерфейсов.

Поэтому добавляется один указатель по задачам, одна проверка подключения и сигнал в существующем отчёте.

## Корневой AGENTS.md

**Раздел «Find the owner first», заменить пункт 3.** Было одно длинное предложение о командах `ctx`, станет:

```md
3. Run `tools/bin/ctx rules <path>` and read each listed file before editing. Look up the task in [reuse](docs/development/reuse.md), then confirm the symbol with `tools/bin/ctx locate <ExactName>` (case-sensitive) and `impact <symbol>`. Use `package|contracts|dependencies|tests <name>` with optional `--json --limit 8`.
   A candidate counts as reusable only when a provider, module facet or command reaches it. Open one production caller. Tests and docs are not callers.
```

**Раздел «Verify», добавить в конец шага 1:**

```md
   Name the reused owner, or the two closest candidates and the guarantee each lacks. Extract only when two production callers share the same decision, errors and transaction rules. Two similar bodies are not enough.
```

**Раздел «Boundaries», добавить к пункту о Composer и модулях:**

```md
  A required dependency is never nullable: Laravel passes null for an unbound optional class without an error. Use `?Type = null` only for a capability that an edition may omit, and test both states.
  A default has one owner. Never write a theme, build, locale or domain as a literal in a signature or caller.
```

**Раздел «Verify», добавить к шагу 2:**

```md
   Run the path the application runs. A stub must not replace the step under test. Damaged stored data must fail, not be skipped.
```

Итог: около +6 строк к нынешним 43. Если владелец инструкций хочет сохранить размер, первым кандидатом на сокращение служит перечень команд `ctx`: его выводит сама команда.

## Вложенные инструкции

| Место | Изменение | Когда |
|---|---|---|
| [`packages/publication/AGENTS.md`](../../packages/publication/AGENTS.md) | `- Publication tests use the production DocumentRepository. Read revisions and references in batches inside the head lock. Report SQL for 1 and 100 pages. ReleaseDefaults owns theme, build, locales and domain.` | сейчас |
| `core/webhooks/AGENTS.md` (новый) | `- Outbound HTTP goes through WebhookFanout and the delivery journal. A transport result is never discarded.` | после CA-09 |
| Остальные пакеты | Не создавать | — |

Вложенный файл оправдан, если правило относится к одному пакету, ошибка уже случалась, а автоматическая проверка невозможна или слишком дорога.

## Руководство [docs/agents](../../docs/agents/README.md)

В таблицу «Маршруты задач» добавить строку:

```md
| Повторное использование | [Указатель по задачам](../development/reuse.md) | Найдите задачу, откройте рабочего вызывающего, проверьте регистрацию. Если запись не помогла, исправьте её в том же PR. |
```

## Порядок работы

```text
задача → reuse.md → ctx locate Имя → ctx impact Имя → есть рабочий вызывающий?
   да  → гарантии совпадают? → да: использовать
                             → нет: назвать отличие, писать у владельца данных
   нет → код не подключён: подключить владельца отдельной задачей либо писать локально и сослаться на неё
Извлекать, когда есть второй рабочий потребитель с тем же решением. В core — когда потребители независимы от CMS.
```

В описании изменения достаточно четырёх строк:

```text
Владелец: …          Использовано: …
Новый код: строк, публичных методов, регистраций, SQL на объект
Почему не подошло: кандидат → недостающая гарантия
Проверено: успех, отказ, повтор, выключенная возможность, N = 1 и N = 100
```

## Как ловить повторения

| Нарушение | Проверка | Статус |
|---|---|---|
| Импорт `Internal`, обратная зависимость, чужая таблица | `tests/Arch` | есть |
| Рост методов, строк и сложности | `scripts/run-qa.sh review <база>` | есть |
| Одинаковые тела методов | `duplicates` в `architecture.php` | есть, сигнал |
| Недостижимый внутренний класс | `CompositionReachabilityArchTest` | есть с пробелом, [CA-07](tasks/CA-07-reachability-signal.md) |
| Новый недостижимый публичный класс | `unreachable` в отчёте PR | предлагается, CA-07 |
| Запросы в цикле | [`AssertsQueryBudget`](../../tests/Support/AssertsQueryBudget.php) с N = 1 и N = 100 | есть, применять к новым спискам |

**Правило обслуживания.** Первый случай исправить. При втором добавить запись в `reuse.md` или уточнить её. При третьем сделать проверку и **удалить** текстовое правило, которое она заменила. Строку `reuse.md` без рабочего вызывающего удалять.

## Проверка правил на двух задачах

### 1. Внутри модуля: список заявок форм через REST

1. `ctx rules packages/forms/src` выводит только корневой `AGENTS.md`.
2. [reuse.md](reuse.md): «Операция», «Страницы с курсором», «Проверить право».
3. `ctx package forms` ведёт к [`FormsModule`](../../packages/forms/src/FormsModule.php). Право `submissions.read` уже объявлено, [`Forms\Inbox::index`](../../packages/forms/src/Inbox.php) уже его проверяет.
4. Образец операции: [`GetPageOperation`](../../packages/content/src/Operations/GetPageOperation.php). Образец курсора: [`WebhookManagement::deliveries`](../../core/webhooks/src/Internal/WebhookManagement.php).

| Что | Где |
|---|---|
| Использовать | Класс с типизированным `handle()`, `#[RequiresPermission('submissions.read')]`, `CursorCodec`, `CursorPageBuilder`, `Inbox`. Контекст приходит аргументом `ExecutionContext` |
| Написать | `packages/forms/src/Operations/ListSubmissionsOperation.php`, описание порядка. Схема выводится из сигнатуры |
| Изменить | [`FormsRepository::listSubmissions`](../../packages/forms/src/FormsRepository.php): условие курсора и второй ключ `id`. Сейчас сортировка только по `created_at`, курсор терял бы строки с одинаковым временем |
| Зарегистрировать | `FormsModule::operations()` |
| Не делать | MCP по умолчанию: в заявках личные данные. Репозиторий, сервис и код в core не нужны |

Проверки: чужой сайт, нет права, одинаковое время, подмена курсора, SQL при 1 и 100 заявках. Индекс начинается с `form_id`, для списка без фильтра нужен план запроса.

**Исправлено после прохода.** Образец курсора работает с `DataScope`, а в CMS доступен `ExecutionContext`, и агенту пришлось бы угадывать аргументы. В [reuse.md](reuse.md#соответствие-контекста) добавлено соответствие.

### 2. Между модулями: уведомить автора о публикации страницы

1. `ctx rules packages/publication/src` выводит корневой и вложенный файлы. Поздняя обработка не должна двигать указатель выпуска.
2. [reuse.md](reuse.md): «Реакция из состава приложения», «Уведомить сотрудника».
3. `ctx locate publication.released` находит [`PublicationReleased`](../../packages/publication/src/Events/PublicationReleased.php). Автора в событии нет.
4. Publication не зависит от Notifications. Связь нужна одному приложению, поэтому её место в `app/Composition`. Образец: [`PublishedSearchServiceProvider`](../../app/Composition/Search/PublishedSearchServiceProvider.php).

| Что | Где |
|---|---|
| Использовать | Класс с `handle(ExecutionContext, PublicationReleased)`, `EventConsumerRegistry::register`, `NotificationCenter::notify`, `TenantContextResolver::current`, `StaffPrincipalLookup` |
| Написать | `app/Composition/Publication/NotifyReleaseAuthor.php` и его провайдер, включение в `Compositions::providersFor` при наличии обоих модулей |
| Добавить у владельца | Узкое чтение автора одного выпуска в [`ReleaseRepository`](../../packages/publication/src/Contracts/ReleaseRepository.php) |
| Не делать | Зависимость Publication от Notifications, персональные данные в событии, свою таблицу отправок |

`requestKey` содержит сайт, номер выпуска и получателя, поэтому повтор события не создаёт второе уведомление. Descriptor указывает `flexcms/publication`, имя потребителя своё. Проверки: повтор, неактивный сотрудник, чужой сайт, новый выпуск раньше уведомления, выключенный модуль без SQL.

**Исправлено после прохода.** `listReleases()` выглядит подходящим, но читает все выпуски сайта. Forms показывает рабочий вызов уведомления, но вручную собирает `TenantContext`. В указателе теперь отдельно названы `TenantContextResolver` и запрет на полный список.
