# Транзакционная доставка событий (Outbox)

[Все пакеты](README.md) · [`core/outbox`](../../core/outbox)

Сохраняет событие вместе с изменением владельца. Поддерживает [классический журнал](../../core/outbox/src/Classic/ClassicOutboxSchema.php) с таблицами `sys_outbox_events`, `sys_outbox_receipts` и [секционированный журнал PostgreSQL](../../core/outbox/src/Schema/SchemaDdlBuilder.php). Состав подписчиков и эффект от обработки остаются у модулей.

В Classic и ModularBox таблицами журнала владеет Foundation. [Миграция](../../core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php) в [области Tenant](../../core/foundation/src/Database/Internal/CoreSchemaSets.php) делегирует DDL классу ClassicOutboxSchema. Драйвер записи выбирает [MessagingRegistrar](../../core/foundation/src/Messaging/Laravel/MessagingRegistrar.php). Наличие SQL в классе драйвера само по себе не устанавливает владельца миграции.

## Пример

Внутри транзакции владельца вызовите [`EventPublisherInterface`](../../core/outbox/src/Contracts/EventPublisherInterface.php) на том же соединении. Передайте имена зарегистрированных получателей.

```php
$receipt = $publisher->publish($db, $envelope, $consumers);
```

## Типичная ошибка и защита

Отправка внешнего запроса до фиксации оставляет эффект после отката. Обработчик должен допускать повторную доставку и сверять область события. Не включайте в полезную нагрузку лишние персональные данные.

## Стоимость

Стоимость растёт с числом событий и получателей. Контролируйте возраст недоставленных событий, повторы и размер журнала. Для секций учитывайте работу [обслуживания](../../core/outbox/src/Schema/PartitionMaintainer.php).

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/outbox`](../../core/outbox/composer.json) · `foundation` · `library` |
| Провайдеры Laravel | — |
| Модуль Packman | — |
| Зависит от | [kernel](kernel.md) `2.0.0`, [wire](wire.md) `2.0.0` |
| Нужен пакетам | [custom-fields](custom-fields.md), [foundation](foundation.md), [runtime](runtime.md), [webhooks](webhooks.md), [forms](forms.md), [publication](publication.md) |
| Остальные требования | `ext-hash *`, `ext-json *`, `ext-pdo *`, `illuminate/database ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Contracts` · [`ConsumerHandlerInterface`](../../core/outbox/src/Contracts/ConsumerHandlerInterface.php), [`DirtySetSignalInterface`](../../core/outbox/src/Contracts/DirtySetSignalInterface.php), [`EventPublisherInterface`](../../core/outbox/src/Contracts/EventPublisherInterface.php), [`RemoteCustodyTransportInterface`](../../core/outbox/src/Contracts/RemoteCustodyTransportInterface.php)
- `DirtySet` · [`DirtySetRedisInterface`](../../core/outbox/src/DirtySet/DirtySetRedisInterface.php)
- `Transport` · [`NatsPublishBridgeInterface`](../../core/outbox/src/Transport/NatsPublishBridgeInterface.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`integration_schema_installer.php`](../../core/outbox/database/migrations/integration_schema_installer.php) | — |

<details>
<summary>Связанные тесты (15)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php`](../../tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php)
- [`tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php`](../../tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php)
- [`tests/Acceptance/Recovery/StaleEpochAndWalGapTest.php`](../../tests/Acceptance/Recovery/StaleEpochAndWalGapTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/ClassicOutboxPg17Test.php`](../../tests/Feature/Core/ClassicOutboxPg17Test.php)
- [`tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php`](../../tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Outbox/MessagingMigrationTest.php`](../../tests/Unit/Core/Outbox/MessagingMigrationTest.php)
- [`tests/Unit/Core/Outbox/OutboxSchemaAndStateMachineTest.php`](../../tests/Unit/Core/Outbox/OutboxSchemaAndStateMachineTest.php)

</details>

<!-- package-reference:end -->
