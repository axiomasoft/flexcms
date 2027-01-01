# События и доставка

[К списку задач](README.md) · [Транзакции и контекст](data.md)

## 16. Опубликовать доменное событие

Разберём доставку уведомлений после приёма формы. Подписчикам достаточно знать идентификатор заявки. Значения полей остаются в таблице владельца.

1. Добавьте [WithEvents](../../core/foundation/src/Modules/Contracts/WithEvents.php) в определение модуля. В [FormsModule::events()](../../packages/forms/src/FormsModule.php) список `publishes` содержит контракт `forms.submission.received.v1`. Для публикации используйте имя `forms.submission.received` и отдельное целое значение версии `1`. При несовместимом изменении согласуйте новую версию с подписчиками.
2. Изучите ветку успешной вставки в [SubmitFormOperation](../../packages/forms/src/Operations/SubmitFormOperation.php). Сформируйте [EventEnvelope](../../core/kernel/src/Events/EventEnvelope.php) с устойчивым `eventId`, версией, временем, источником, областью маршрутизации, идентификатором корреляции и полезной нагрузкой. В примере `_context` хранит скалярную проекцию, `_eventVersion` задаёт версию контракта.
3. В той же транзакции передайте **то же подключение** в `$eventPublisher->publish($conn, $envelope)`. Проверьте, что в выбранном составе есть [EventPublisherInterface](../../core/outbox/src/Contracts/EventPublisherInterface.php). В примере форм он опционален. Если доставка обязательна, выявляйте отсутствие поставщика до записи.
4. Отделяйте локальный сигнал Laravel после записи от долговечной доставки. При повторном запросе с тем же ключом должна вернуться прежняя заявка без второго события. При откате в базе не должно остаться ни заявки, ни события.

```sh
scripts/run-qa.sh pg tests/Feature/Forms/FormIdempotencyAndRetentionTest.php tests/Feature/Core/ClassicOutboxPg17Test.php
```

## 17. Подключить обработчик классического outbox

1. Реализуйте [OutboxEventConsumer](../../core/foundation/src/Messaging/Contracts/OutboxEventConsumer.php) с методом `consume(ExecutionContext $context, ClassicOutboxEvent $event): void`. Выберите стабильное имя подписчика. Смена имени влияет на распознавание повторных доставок.
2. Добавьте запись в `events()['consumers']` модуля и зарегистрируйте зависимости обработчика в провайдере. Для форм запись соответствует следующей структуре.

```php
[
    'event' => SubmitFormOperation::EVENT_SUBMISSION_RECEIVED,
    'version' => SubmitFormOperation::EVENT_VERSION,
    'handler' => DeliverFormSubmissionConsumer::class,
    'consumer' => DeliverFormSubmissionConsumer::CONSUMER_NAME,
]
```

3. Перекомпилируйте реестры. [OutboxEventProcessor](../../core/foundation/src/Messaging/OutboxEventProcessor.php) выбирает активные модули по типу и версии события и вызывает каждый обработчик в восстановленном контексте. [DeliverFormSubmissionConsumer](../../packages/forms/src/Events/DeliverFormSubmissionConsumer.php) дополнительно сопоставляет установку, сайт и идентификаторы формы.
4. Сделайте внешний эффект идемпотентным по идентификатору события или заявки и адресату. Сбой возможен после внешнего вызова, но до сохранения квитанции. Отдельно проверьте повтор после такого сбоя, временную ошибку транспорта и отказ при несовпадении области.
5. [Команда доставки](../../core/foundation/src/Messaging/Console/WorkEventsCommand.php) действительно вызывает подписчиков. На тестовой установке с изолированными транспортами выполните один проход. Сопоставьте `claimed`, `sent`, `deduplicated`, `failed` и `leaseLost` с ожидаемыми событиями. Проверяйте эти счётчики даже при `ok=true`.

```sh
scripts/run-qa.sh exec php artisan flex:events:work --once --limit=10 --json
scripts/run-qa.sh pg tests/Feature/Core/AssembledOutboxDeliveryTest.php
```

Для `distributed` проверьте отдельный путь через секционированный PostgreSQL outbox в [PartitionedOutboxAndIntentPg17Test](../../tests/Feature/Core/PartitionedOutboxAndIntentPg17Test.php). При восстановлении используйте [процедуру сверки доставки](../operations/RECOVERY-AND-RELEASE.md), чтобы избежать повторной отправки уже принятых сообщений.
