# UR-02: Синхронизация `tenant` во `flexcrm` до `6f29e3f6` (Variant A)

- **Upstream-репозиторий:** `axiomasoft/tenant` (`flexcms`: `6f29e3f6`, `~/projects/packages/tenant`: `6f29e3f6`, `flexcrm`: `d68d86d`)
- **Статус:** Не требуется изменений upstream — коммит уже опубликован; задача фазы `P10` во `flexcrm`
- **Связанные фазы:** [P10](../../phases/P10.md)

## Что уже есть
- `6f29e3f6` содержит Variant A (`php/{core,laravel,postgres,panels}`), `RuntimeScopeResolver` и PHP 8.5/8.6 совместимость.

## Точечный запрос
- Обновить в `flexcrm` путь path-репозитория с устаревшего `packages/*` на `php/*` и пин `d68d86d` → `6f29e3f6`.

## Критерий закрытия
- Обе системы закреплены на `6f29e3f6` и проходят тесты изоляции.
