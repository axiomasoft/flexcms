# CA-23. Остальные находки

**Приоритет:** P3. **Зависимости:** указаны в строках. **Владельцы:** пакеты из таблицы. Каждая строка независима, один коммит на строку.

Находки подтверждены чтением кода на `cf43e776`. Время и частота не измерялись.

| Находка | Что сделать | Оценка |
|---|---|---:|
| [`AuditSeoOperation`](../../../packages/publication/src/Operations/AuditSeoOperation.php) читает каждую страницу отдельным запросом | Выполнено: `DocumentRepository::readMany($ctx, $manifest->documents)` ([done.md](../done.md)) | N → 2 запроса |
| [`ResolvePage::layout`](../../../packages/publication/src/Queries/ResolvePage.php) читает меню и разделы по одному | Выполнено: `DocumentRepository::readMany($scope, $needed)` ([done.md](../done.md)) | S → 2 запроса |
| Контракт [`Messaging\Contracts\Outbox`](../../../core/foundation/src/Messaging/Contracts/Outbox.php) и `SqlOutbox` привязаны, но приложение пишет события через `EventOutbox` | Ожидает решения CA-08: `OutboxRelay` входит в `php-api.json`; проверить, нужен ли `SqlOutboxRelay` режиму `modular-box` | около −270 |
| Блоки описываются двумя формами: `Block` и массивом | Массив остался у [Chat](../../../packages/chat/blocks/ChatWidget/Definition.php) и [Extensions](../../../core/extensions/blocks/Notice/Definition.php): они не зависят от Render. Для Chat можно добавить зависимость. Core не может зависеть от CMS, поэтому массив не удалять, пока владелец не решит судьбу блока `Notice` | ±0 |
| `ContentAuthorizer::$nodeId` влияет только на текст ошибки, хотя выглядит как проверка документа | Выполнено: описано в PHPDoc `assertAllowed()` и `can()` ([done.md](../done.md)) | 0 |
| [`examples/studio-pickup-demo`](../../../examples/studio-pickup-demo) занимает 6,6 тыс. строк, из них 4,7 тыс. PHP | После CA-16 и [CA-17](CA-17-container.md) пройти пример как новый разработчик и записать, что ещё лишнее. Это проверка удобства, а не цель по строкам | не оценивалась |

## Приёмка

- Для чтений: число SQL одинаково при 1 и 100 страницах, ответ не изменился.
- Для удалений: `scripts/run-qa.sh qa`, `scripts/run-qa.sh pg`, поиск строкового имени.

**Откат:** revert коммита строки.
