# События и доставка

[К списку задач](README.md) · [Транзакции и контекст](data.md)

## 16. Опубликовать доменное событие

Разберём доставку уведомлений после приёма формы. Подписчикам достаточно знать идентификатор заявки. Значения полей остаются в таблице владельца.

1. Опишите событие классом. Свойства конструктора становятся полезной нагрузкой, поэтому допустимы только скаляры, массивы и `null`. Пример — [SubmissionReceived](../../packages/forms/src/Events/SubmissionReceived.php).

```php
#[StoredEvent('forms.submission.received')]
final readonly class SubmissionReceived
{
    public function __construct(
        public string $submissionId,
        public string $formId,
        public string $formHandle,
        public string $submittedAt,
        public string $actorKind = 'guest',
        public string $actorId = 'guest',
        public ?string $restoreEpoch = null,
    ) {}
}
```

2. Опубликуйте его через [EventOutbox](../../core/foundation/src/Messaging/EventOutbox.php) в той же транзакции и на том же подключении, что и запись. Версию, область, контекст и контрольную сумму добавит ядро.

```php
$this->outbox->publish(
    $connection,
    $scope,
    new SubmissionReceived($id, $form->id, $form->handle, $submittedAtIso),
    eventId: $id,
);
```

   Передайте `stream`, только если события одной записи нужно доставлять по порядку. Неудачное событие потока задерживает следующие. Внедряйте `EventOutbox` как обязательную зависимость. При `?EventOutbox $outbox = null` пропавшая привязка останется незамеченной, и события исчезнут без ошибки.
3. Укажите класс в `events()['publishes']` [модуля](../../packages/forms/src/FormsModule.php). Новое необязательное свойство совместимо. Для любого другого изменения задайте `version: 2` и согласуйте переход с подписчиками.
4. Отделяйте локальный сигнал Laravel после записи от долговечной доставки. При повторном запросе с тем же ключом должна вернуться прежняя заявка без второго события. При откате в базе не должно остаться ни заявки, ни события.

```sh
scripts/run-qa.sh pg tests/Feature/Forms/FormIdempotencyAndRetentionTest.php tests/Feature/Core/ClassicOutboxPg17Test.php
```

## 17. Подключить обработчик классического outbox

1. Создайте класс с методом `handle()`. Второй параметр определяет событие. Пример — [DeliverFormSubmissionConsumer](../../packages/forms/src/Events/DeliverFormSubmissionConsumer.php).

```php
public function handle(ExecutionContext $context, SubmissionReceived $event): void
```

2. Объявите его в модуле. Ключ — стабильное имя подписчика. По нему распознаются повторы, поэтому после переименования сохранённые события придут снова.

```php
public function events(): array
{
    return [
        'publishes' => [SubmissionReceived::class],
        'consumers' => ['flexcms/forms:deliver_submission' => DeliverFormSubmissionConsumer::class],
    ];
}
```

   Неверная сигнатура останавливает компиляцию модулей. Нагрузка, которая не подходит классу, считается неудачной доставкой. Если обработчику нужна вся строка outbox, реализуйте [OutboxEventConsumer](../../core/foundation/src/Messaging/Contracts/OutboxEventConsumer.php) и объявите его полной записью с ключами `event`, `version` и `handler`.
3. Перекомпилируйте реестры. [OutboxEventProcessor](../../core/foundation/src/Messaging/OutboxEventProcessor.php) выбирает активные модули по типу и версии события и вызывает каждый обработчик в восстановленном контексте.
4. Сделайте внешний эффект идемпотентным по идентификатору события или заявки и адресату. Сбой возможен после внешнего вызова, но до сохранения квитанции. Отдельно проверьте повтор после такого сбоя, временную ошибку транспорта и отказ при несовпадении области.
5. [Команда доставки](../../core/foundation/src/Messaging/Console/WorkEventsCommand.php) действительно вызывает подписчиков. На тестовой установке с изолированными транспортами выполните один проход. Сопоставьте `claimed`, `sent`, `deduplicated`, `failed` и `leaseLost` с ожидаемыми событиями. Проверяйте эти счётчики даже при `ok=true`.

```sh
scripts/run-qa.sh exec php artisan flex:events:work --once --limit=10 --json
scripts/run-qa.sh pg tests/Feature/Core/AssembledOutboxDeliveryTest.php
```

Для классического журнала PostgreSQL проверьте [ClassicOutboxPg17Test](../../tests/Feature/Core/ClassicOutboxPg17Test.php) (секционированный outbox для `distributed` удалён по [ADR-013](../decisions/ADR-013-local-runtime-topologies.md)). При восстановлении используйте [процедуру сверки доставки](../operations/RECOVERY-AND-RELEASE.md), чтобы избежать повторной отправки уже принятых сообщений.
