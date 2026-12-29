# J02 · `Blueprints`, черновик, ревизия, релиз и маршруты

- **Контракты:** [K07](../specs/contracts/K07-content-blueprints-publication-and-render.md)
- **Эталон:** [document-and-release.json](../golden-vectors/document-and-release.json) · **Фазы:** [P06](../phases/P06.md), [P07](../phases/P07.md)

## Пошаговый сценарий

1. Скомпилировать `Blueprint` через off-web `ProposalImporter` → unified diff → `ProposalPhpAstVerifier` → `ChangePlan` → `PackmanMigration`.
2. Создать `Document` (`UUIDv7`) и вариант `/delivery` (`ru`). Сохранить `Draft` (`d1 → d2`) с неизвестным форме полем, явным `null`, `false`, `0` и `[]`.
3. Повторить сохранение `d2` с тем же `(operation_key, input_hash)` — получить прежний `version = 2` без инкремента.
4. Запечатать `Revision` `r1` и выпустить `Release` `release_no = 1`; затем создать `d3` (текст «Обновление»), запечатать `r2`.
5. Проверить, что анонимные HTML и HTTP API v1 видят `r1` до вызова `PublishRelease`, и оба синхронно переключаются на `r2` после `release_no = 2`.
6. Потерять outbox-событие `publication.released` и выполнить 100 запросов к origin: все 100 видят `release_no = 2`.
7. Добавить 301-редирект `/old-delivery → /delivery` и выпустить `release_no = 3`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `WebDdlBlocked` | Попытка DDL из HTTP-обработчика `/admin` | `web_ddl_forbidden` | Runtime DDL из веб-запроса |
| `AstRejectsEval` | PHP-патч с `eval()`/`shell_exec()` | `ProposalPhpAstVerifier` отклоняет | Небезопасный патч принят |
| `RefMultisetCorrupt` | Удалить 1 строку `cms_references` | `PublishRelease` остановлен до смены head | Опубликован битый индекс ссылок |
| `RedirectWithoutTarget` | Вставить `kind='redirect'` без `canonical` | PG SQLSTATE `23514 missing_canonical` | Битый редирект или цепочка |
| `PathTooLongOrNonNfc` | Путь > 1536 байт или NFD | CHECK/нормализатор отклоняет | Превышен ключ B-tree |
| `CrossLocaleCollision` | Одинаковый `/about` для `ru` и `en` | `pub_routes_external_uq` отклоняет | Коллизия маршрутов |

## Пороги приёмки
- 0 смешанных релизов, 0 потерянных неизвестных полей, 100/100 актуальных чтений origin при потерянном событии прогрева.
