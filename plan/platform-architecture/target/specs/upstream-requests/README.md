# Реестр upstream-заявок (`extra/vendors/` — read-only, решение A1)

> В монорепозитории `flexcms` каталог `extra/vendors/` является строго **read-only**. Любое изменение библиотек `packman`, `azguard`, `vaulter`, `tenant`, `commerz`, `chatom`, `themeply` (upstream `themeon`) выполняется отдельным PR в upstream-репозитории `/home/vostrikov/projects/packages/<vendor>`, выпускается новым тегом/SHA, прописывается в `extra/manifest.json` и затягивается командой `composer vendor:sync`.

## Сводка всех 4 заявок

| ID | Вендор | Суть | Блокирует ли фазу? | Текущий host-fallback в монорепо |
|---|---|---|:---:|---|
| [UR-01](UR-01-packman.md) | `packman` | Платформенные фасеты `With*`, оффлайн compile-time реестр и перенос `CoreX\Schema` в `packman/schema` | **Нет** | `CoreX\Modules\Contracts\*` + `CoreX\Schema\*` ([P02](../../phases/P02.md)) |
| [UR-02](UR-02-azguard.md) | `azguard` | Опциональная конфигурация `SchemaScope` у `AzGuardSchemaSets` / `AuditSchemaSets` | **Нет** | `SchemaGroupExecutor` запускает `Dedicated → Central → Tenant` раздельно ([P02](../../phases/P02.md), [P03](../../phases/P03.md)) |
| [UR-03](UR-03-vaulter.md) | `vaulter` | Баг конфига `vaulter-drive.scan.scanner` → `vaulter-media.scan.scanner` в `MediaModule.php:137` | **Нет** | Явный DI-бинд `ClamAvContentScanner` в `core/media` ([P05](../../phases/P05.md)) |
| [UR-04](UR-04-commerz.md) | `commerz` | 3 DDL-усиления таблицы `cmz_checkout_offers` (FK, prune-индекс, триггер неизменяемости) | **Нет** | Прикладные проверки в `ConfirmedOrderPlacement` + интеграционные тесты ([P10](../../phases/P10.md)) |

## Процесс применения новой версии вендора

1. Выполнить PR в `/home/vostrikov/projects/packages/<vendor>`, прогнать тесты владельца и выпустить тег/коммит.
2. Обновить пин и ожидаемый SHA-256 дерева в `extra/manifest.json`.
3. Выполнить `php scripts/sync-vendors.php --verify` (`composer vendor:verify`).
4. Удалить соответствующий host-fallback (если указано в карточке `UR-*`) и прогнать `make qa && make test-pg`.
