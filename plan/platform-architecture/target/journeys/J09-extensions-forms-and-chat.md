# J09 · Расширения (lease CAS), формы и чат (`products/chat`)

- **Контракты:** [K02](../specs/contracts/K02-module-sdk-compilation-and-locks.md), [K05](../specs/contracts/K05-operations-idempotency-and-mcp.md)
- **Эталон:** [module-manifest.json](../golden-vectors/module-manifest.json) · **Фазы:** [P08](../phases/P08.md), [P10](../phases/P10.md)

## Пошаговый сценарий

1. **`packages/extensions`:** создать заявку `install` для подписанного data-пакета; проверить двойной клик и потерю 60s lease — ровно 1 эффективная установка (`ext_requests_pending_uq`).
2. Убедиться, что `enable` НЕ публикует черновики и НЕ выполняет DDL/PHP. Отключить пакет → проверить скрытие блока через `PrepareExtensionFallback` + `PublishRelease`. Включить повторно → убедиться, что старое содержимое НЕ возвращается без явного нового `PublishRelease`.
3. **`packages/forms`:** отправить форму с `Idempotency-Key`, проверить уведомление (`core/notifications`), HMAC-вебхук (`core/webhooks`), повтор и удаление по `retention_days` (`core/scheduler`).
4. **`products/chat`:** привязать пространство сайта (`SiteSpaceRepository::bindSpace()` с явными NOT NULL `id` и `chatom_space_id`), открыть тред и отправить сообщение через `ChatManager` под ролью с `chat.write`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `StaleLeaseRejected` | Воркер с просроченным `lease_no` / старым `restore_epoch` | CAS обновил 0 строк | Двойное применение пакета |
| `DataPkgNoDdl` | Пакет с `kind='data'` пытается запустить миграцию | Отказ до активации | Исполнение произвольного DDL |
| `TwoPendingExtRejected` | Вторая заявка для того же `package_id` | `ext_requests_pending_uq` отклоняет | Гонка установок |
| `ChatWriteSeparate` | Пользователь с `chat.read` без `chat.write` жмёт `reply` | `403 forbidden` | Обход права записи в чате |
| `ChatSpaceNotNullCols` | `bindSpace()` на чистой PG 17 БД | Вставка успешна (`id` и `chatom_space_id` заполнены) | Ошибка NOT NULL |
| `ChatomStepMigration` | Запуск `SchemaGroupExecutor` с `ChatomMigrationResolver` | Миграции `StepMigration` выполнены без ошибок | Сбой несовместимости с `PackmanMigration` |

## Пороги приёмки
- 0 авто-публикаций при `enable`; 100% идемпотентность форм; 0 прямых обходов `ChatManager`.
