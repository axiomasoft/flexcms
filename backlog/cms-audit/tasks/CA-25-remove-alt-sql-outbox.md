# CA-25. Удалить альтернативный SQL outbox и переименовать `BrokerPublisherConsumer`

**Приоритет:** P1. **Зависимости:** [ADR-013](../../../docs/decisions/ADR-013-local-runtime-topologies.md). **Владелец:** `core/foundation`.

## Цель

Оставить единственный путь публикации событий: `Module → EventOutbox → EventPublisherInterface → ClassicOutboxDriver → sys_outbox_events → ClassicOutboxDispatcher → OutboxEventProcessor`.

## Объём

1. Удалить из `core/foundation/src/Messaging/`:
   - `Contracts/Outbox.php`, `Contracts/OutboxRelay.php`
   - `Internal/SqlOutbox.php`, `Internal/SqlOutboxRelay.php`
   - `Data/LeasedMessage.php`
   - `Exceptions/OutboxLeaseLost.php`, `Exceptions/OutboxRefused.php`
   - Привязки, `MessagingFixtures::outbox()`, эксклюзивные коды ошибок и профильные тесты.
2. Переименовать `DistributedBrokerPublisherConsumer` → `BrokerPublisherConsumer`, **сохранив идентификатор квитанции `flexcms/foundation:broker_publisher`**.
3. Сохранить `MessageEnvelopeMapper` (используется в `core/custom-fields` и `SqlInbox`).
4. Добавить сквозной тест устаревшей эпохи: запустить воркер после ротации эпохи и подтвердить, что запрещённые внешние эффекты не выполняются.

## Приёмка

- `scripts/run-qa.sh pg tests/Feature/Core/AssembledOutboxDeliveryTest.php tests/Feature/Core/ClassicOutboxPg17Test.php`
- `scripts/run-qa.sh exec vendor/bin/phpunit tests/Arch`
- `scripts/run-qa.sh exec php tools/release/lock-editions.php` и `package-reference.php`
- Проверка с включённым и выключенным `DurableMessagePublisher`.
