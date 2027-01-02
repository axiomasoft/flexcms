# CA-11. Сделать запуск фоновых команд явным

**Приоритет:** P1, эксплуатационный риск. **Зависимости:** нет. **Владельцы:** пакеты команд, `core/system` для проверки.

## Доказательство

В планировщике Laravel зарегистрированы две команды: `flex:events:work --once` ([`ConsoleRegistrar`](../../../core/foundation/src/Foundation/Laravel/ConsoleRegistrar.php)) и `flex:approvals:expire` ([`WorkflowServiceProvider`](../../../core/workflow/src/WorkflowServiceProvider.php)).

Следующие команды есть в коде и автоматической части карточек, но их запуска нет ни в коде, ни в руководствах:

| Команда | Что стоит без запуска |
|---|---|
| `flex:scheduler:sweep` | отложенная публикация ([`ScheduledReleasePlanner`](../../../packages/publication/src/Scheduling/ScheduledReleasePlanner.php)), сроки хранения форм |
| `flex:media:sweep` | повтор преобразований и удаление файлов |
| `flex:notifications:sweep`, `flex:workflow:sweep` | повторы доставки и запуска процессов |
| `flex:webhooks:deliver`, `flex:search:work`, `flex:custom-fields:work`, `flex:operations:bulk-work`, `flex:tenancy:wakeup-root-sweep` | работа соответствующей возможности |
| `flex:audit:prune`, `flex:messaging:prune`, `flex:messaging:prune-pubsub`, `flex:notifications:prune`, `flex:operations:prune`, `flex:webhooks:prune` | рост таблиц |

[Контрольный список](../../../docs/release-checklist.md) требует работающих обработчиков, но не называет команды. Возможно, внешняя среда их запускает. В репозитории этого не видно.

## Минимальное изменение

1. Для `flex:scheduler:sweep` и `flex:media:sweep` добавить запись расписания в провайдер владельца по образцу `WorkflowServiceProvider`. Тогда выключенный модуль не создаст задачу.
2. Остальные команды разобрать с владельцами: расписание, постоянный процесс или ручной запуск. `flex:search:work` требует `entity` и `generation`, его нельзя ставить в расписание вслепую.
3. Проверку в `flex:doctor` добавлять, только если владелец уже хранит отметку последнего прохода или самый старый просроченный элемент.

Общий реестр фоновых задач не создавать. У Laravel он уже есть. Машины состояний команд различаются, см. [architecture.md](../architecture.md#фоновая-работа).

**Эффект (оценка):** +2…12 строк. Каждая запись добавляет запуск PHP и минимум один запрос на проход. Интервал должен быть настраиваемым.

**Риски.** Двойной запуск с внешним cron. Захват строк защищён `SKIP LOCKED`, дополнительно нужен `withoutOverlapping()`. Для нескольких арендаторов `flex:scheduler:sweep` обслуживает только текущее подключение, нужен явный обход.

## Приёмка

- `php artisan schedule:list` показывает команды владельцев и не показывает команды выключенных возможностей.
- Публикация на ближайшую минуту выполняется через `schedule:run` без ручного вызова.
- Два одновременных прохода выполняют задание один раз.

**Миграция:** найти и снять дубли внешнего cron. **Откат:** убрать записи, просроченная работа останется в таблицах.
