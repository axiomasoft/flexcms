# CA-15. Убрать старый договор операции из Tools

**Приоритет:** P1. **Зависимости:** нет. **Владельцы:** `core/tools`, `core/operations`, `core/webhooks`.

## Доказательство

Операции модулей описываются типизированным `handle()`. Инструменты ИИ, объявленные отдельно, всё ещё обязаны реализовать `OperationHandler`: [`ApiToolValidator`](../../../core/tools/src/Internal/ApiToolValidator.php) и [`GuardedToolInvoker`](../../../core/tools/src/Internal/GuardedToolInvoker.php). Разработчик видит два способа описать одно действие. Прежний интерфейс реализуют ещё `BulkSubmitGateway`, `WebhookOperation` и девять классов в `Operations/Testing`.

## Минимальное изменение

1. Научить два класса Tools принимать любой обработчик, который читает `OperationBinding::read()`. Вызов делать через `TypedOperationHandler`.
2. Перевести `WebhookOperation` и тестовые обработчики.
3. `BulkSubmitGateway` оставить: он принимает произвольную полезную нагрузку другой операции.
4. Пометить `OperationHandler` внутренним для динамических обработчиков.

**Эффект (оценка):** −100…−150 строк. **Риск:** порядок проверок ИИ. Его не менять.

## Приёмка

- Инструмент с типизированным `handle()` проходит запрет, лимит, проверку ввода и повтор так же, как прежний.
- `scripts/run-qa.sh pg tests/Feature/Tools tests/Feature/Operations`, снимки OpenAPI и MCP без изменений.

**Откат:** revert. Сохранённых данных нет, но хеш договора операции входит в ключ повтора. Сверьте его для `WebhookOperation`.
