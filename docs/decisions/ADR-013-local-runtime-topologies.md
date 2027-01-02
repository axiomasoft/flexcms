# ADR-013. Локальные топологии исполнения ядра (`classic` и `modular-box`)

**Статус:** Принято, 2 января 2027.
**Владелец:** архитектор платформы.
**Потребители:** редакции `platform-core`, `cms`, `agency`.
**Дата пересмотра:** 2027-07-01.
**Заменяет:** распределённую часть [экосистема ADR-003](../../plan/ecosystem-unification/target/adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md).

## Решение

> **Ядро FlexCMS поддерживает две топологии исполнения — `classic` и `modular-box`.**
>
> Операции выполняются локально. Обе топологии используют единый транзакционный журнал событий (`sys_outbox_events` / `sys_outbox_receipts`). Изоляция данных, авторизация, идемпотентность, подтверждения доставки и восстановление после сбоя являются обязательными гарантиями платформы.
>
> Распределённое исполнение, межсервисный транспорт, протокол допуска ячеек и специализированная доставка событий принадлежат продукту, которому они необходимы.
>
> Ядро предоставляет только подтверждённые потребителями точки расширения. Реализации внешних продуктов подключаются на уровне композиции.
>
> Код без действующего потребителя удаляется. История Git достаточна для повторного изучения прежней реализации.

## Причина (вариант C)

- `config/topology.php` уже маршрутизирует все операции локально.
- Ни одна поставляемая редакция не собирает распределённую топологию, но все три тянут `flexcms/wire`.
- Распределённая инфраструктура проникает в конфигурацию, DI, шину операций, обработку ошибок, миграции и тесты.
- Сохранение без потребителя (вариант A) фиксирует стоимость сопровождения. Вынос в отдельный пакет без живого потребителя (вариант B) создаёт пакет без даты запуска, эксплуатации и интеграционных тестов.

Пересмотр варианта B возможен, когда появится именованный продукт с датой запуска, владельцем эксплуатации и исполняемыми интеграционными тестами.

## Классификация четырёх групп CA-08

| Группа | Решение | Владелец |
|---|---|---|
| 1. Гарантии восстановления и выпуска (`ReconcileRecovery`, `VerifyRestoredSet`, `ReconcileRelease`) | **Сохранить и вывести в CLI оператора** (`flex:recovery:verify`, `flex:recovery:reconcile`, `flex:release:reconcile`) | `core/system` |
| 2. Ячейки, Wire, партиционированный outbox, cell runtime | **Удалить выборочно**, включая достижимый интеграционный код; сохранить `modular-box`, `TenantSqlTransaction`, `core/outbox/src/Classic/`, `EventOutbox`, `OutboxEventProcessor`, `SqlInbox` и опциональный `BrokerPublisherConsumer` (с прежним идентификатором квитанции `flexcms/foundation:broker_publisher`) | `core/foundation`, `core/operations`, `core/runtime`, `core/outbox`, `core/wire`, `core/kernel` |
| 3. Библиотеки без потребителя (`MoneyAmount`, `StateMachine`, `PgTableReferenceScanner` и др.) | **Удалить** (сохранить `StateMachineSqlGuard` и `SqlStatementAnalyzer`) | `core/kernel` |
| 4. Тестовая поддержка (`core/testing`) | **Сохранить**, удалить `ServiceComponentTestCase` вместе с cell bootstrap | `core/testing` |
| Альтернативный SQL outbox из CA-23 (`Outbox`, `OutboxRelay`, `SqlOutbox`, `SqlOutboxRelay`, `LeasedMessage`, `OutboxLeaseLost`, `OutboxRefused`) | **Удалить целиком**; оставить `MessageEnvelopeMapper` | `core/foundation` |

## Ограничения и порядок выполнения

Задачи разложены в `backlog/cms-audit/tasks/`:
1. **CA-25** — `core/foundation`: удалить альтернативный SQL outbox, переименовать `DistributedBrokerPublisherConsumer` → `BrokerPublisherConsumer`, добавить end-to-end тест устаревшей эпохи.
2. **CA-26** — `core/system`: CLI-команды восстановления и сверки релиза.
3. **CA-27** — `core/operations` + `core/kernel` + `config/topology.php`: только локальная маршрутизация.
4. **CA-28** — `core/runtime` + `core/testing`: удалить cell bootstrap, admission и Wire-проекцию.
5. **CA-29** — `core/outbox`: вынести 3 общие зависимости (`EqualJitterBackoff`, валидация идентификаторов, `RuntimePoisonedException`) и удалить партиционированную инфраструктуру.
6. **CA-30** — `core/wire` + редакции: удалить пакет целиком, пересобрать метаданные.
7. **CA-31** — `core/kernel`: удалить утилиты без потребителя (`Money`, `StateMachine`, `PgTableReferenceScanner`).
