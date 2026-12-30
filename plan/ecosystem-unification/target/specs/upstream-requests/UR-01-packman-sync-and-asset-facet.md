# UR-01: Публикация `packman@22c62dbb` в upstream

- **Upstream-репозиторий:** `axiomasoft/packman` (`flexcms`: `22c62dbb`, локальный checkout: `909b7472`, `flexcrm`: `909b7472`)
- **Статус:** Блокирует `P10` (в `flexcms` уже используется `22c62dbb`)
- **Связанные фазы:** [P06](../../phases/P06.md), [P07](../../phases/P07.md), [P10](../../phases/P10.md)

## Точечный запрос
1. Опубликовать `22c62dbbd6155af390f79e336a3594fdf91254af` в каноническую ветку `origin/main` репозитория `axiomasoft/packman`.
2. *(Отдельным будущим PR, не смешивать с `22c62dbb`)* рассмотреть универсальный фасет `WithAssets` в `packman/core`.

## Критерий закрытия
- После `git fetch origin` в `~/projects/packages/packman` выполняется `git merge-base --is-ancestor 22c62dbbd6155af390f79e336a3594fdf91254af origin/main`.
