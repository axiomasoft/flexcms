# CA-09. Подключить источник событий к `core/webhooks`

**Приоритет:** P1. **Зависимости:** нет, отказ вебхука формы [уже исправлен](../done.md). **Владельцы:** `core/webhooks`, затем `packages/forms`.

## Доказательство

- [`WebhookFanout::accept`](../../../core/webhooks/src/Internal/WebhookFanout.php) единственный способ создать доставку из события.
- Его вызывает только `WebhookMessagePublisher`, на который нет ссылок.
- Реализацию `DurableMessagePublisher` никто в репозитории не привязывает.

При включённой возможности можно создать подписку через API, но собранное приложение не создаст для неё доставку. Вывод получен чтением регистраций. Сквозного теста от outbox до доставки нет.

Forms решил ту же задачу рядом: своя подпись, адрес, разрешение DNS и отправка в [`DeliverFormSubmissionConsumer`](../../../packages/forms/src/Events/DeliverFormSubmissionConsumer.php), около 90 строк, с повтором через outbox, но без журнала доставок, `WebhookEgressPolicy` и ручного повтора. Это прямой пример локального решения при неподключённом общем механизме.

## Статус

- **Шаг 1 (выполнен в `ca-09-webhook-producer`):** `core/webhooks` подключён к outbox (`WebhooksModule`, `WebhookOutboxConsumer`, общий `MessageEnvelopeMapper::fromOutboxEvent()`/`eventVersion()`, `HostNamedWorkPrincipal`, `WebhookTopicCatalogue::has`, проверка топика и эпохи до `Inbox::claim()`, удалён `WebhookMessagePublisher`).
- **Шаг 2 (ожидает решения владельца):** перевод `notifyConfig.webhook` в `packages/forms` на подписки.

## Минимальное изменение

**Шаг 1, подключение (сделано).** Сначала красный сквозной тест: подписка, событие `forms.submission.received`, одна запись доставки. Затем потребитель outbox в `core/webhooks`, который передаёт событие в `WebhookFanout`. Ему нужны события любого типа, поэтому он реализует `OutboxEventConsumer`, а не типизированный `handle()`. Добавлен `WebhooksModule` (`whk`, `WithSchema`), потребитель регистрируется программно провайдером `WebhookBindingsRegistrar` (при выключенной capability — 0 SQL). Разбор `ClassicOutboxEvent` в `MessageEnvelope` вынесен в `MessageEnvelopeMapper::fromOutboxEvent()`/`eventVersion()` со строгими проверками. `WebhookMessagePublisher` удалён.

События без объявленной темы пропускать до `Inbox::claim`. Сейчас `WebhookTopicCatalogue::get` вызывается для каждого сообщения.

**Шаг 2, решение по Forms.** Адрес формы хранится в `notifyConfig.webhook`, подписки живут отдельно. Перевод формы на подписку удаляет локальную доставку, но меняет формат тела, идентификатор и место настройки. Делать после согласования с владельцем получателей.

| Вариант | Решение |
|---|---|
| Убрать API подписок | Допустимо, если продукт его не использует. Тогда шаги 1–2 отменяются, и Forms остаётся с текущей доставкой |
| Forms навсегда отдельно | Нет, если движок подключён |
| Один движок | **Да**, в два шага |

**Эффект (оценка):** шаг 1 +40…70 строк, −27 (`WebhookMessagePublisher`). Шаг 2 −90…−110. Цена включённой возможности: один потребитель на событие outbox и запрос подписок по теме. При выключенной — ноль.

**Риски.** Двойная доставка форм в переходный период, неверное имя темы, персональные данные в проекции. Тема и проектор задаются явно.

## Приёмка

- Одно событие и две подписки дают две доставки. Повтор события не добавляет строк.
- Отозванная подписка и чужая область не получают событие. Запрещённый адрес отклоняет `WebhookEgressPolicy`.
- Выключенная возможность не добавляет SQL в обработку outbox.
- `scripts/run-qa.sh pg tests/Feature/Core/WebhooksHardeningPg17Test.php tests/Feature/Core/AssembledOutboxDeliveryTest.php tests/Feature/Forms`

**Миграция:** шаг 2 требует переноса `notifyConfig.webhook` в подписки с проверкой секретов. **Откат:** шаг 1 отключается удалением потребителя. Шаг 2 откатывать до удаления старых настроек.
