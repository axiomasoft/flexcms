# UR-03: Синхронизация `azguard` до `f8357d26` и multi-scope заметка

- **Upstream-репозиторий:** `axiomasoft/azguard` (`flexcms`: `f8357d26`, `~/projects/packages/azguard`: `f8357d26`, `flexcrm`: `9b03ad1`)
- **Статус:** Неблокирующая для `P01`–`P09`; синхронизация в `P10`
- **Связанные фазы:** [P03](../../phases/P03.md), [P10](../../phases/P10.md)

## Что уже есть
- `f8357d26` поддерживает 2-осевой `AccessScope(TenantRef, AssignmentScopeRef)` с регистрируемыми типами scope (`site`, `app`, `workspace`, `project`).

## Точечный запрос в upstream
1. Обновить `flexcrm` с `9b03ad1` на `f8357d26`.
2. *(Опционально)* Поддержка конфигурируемого `azguard.schema.scope` (`central | tenant`) на `AzGuardSchemaSets`.

## Fallback в монорепо
- `SchemaGroupExecutor` выполняет `azguard` отдельным проходом по `Central`.

## Критерий закрытия
- Обе системы закреплены на `f8357d26`.
