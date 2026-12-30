# Upstream-заявки (`extra/vendors/*` — строго read-only)

6 базовых вендоров в `flexcms/extra/vendors/`: **5 Composer** (`packman`, `azguard`, `tenant`, `vaulter`, `chatom`) + **1 npm** (`themeply`). Все изменения — только в upstream `axiomasoft/*`.

| ID | Вендор | Тип | Текущий SHA `flexcms` | Текущий SHA `flexcrm` | Целевой SHA | Статус |
|---|---|---|---|---|---|---|
| [UR-01](UR-01-packman-sync-and-asset-facet.md) | `packman` | Composer | `22c62dbb` | `909b7472` | `22c62dbb` | Блокирует `P10` (нужен push `22c62dbb`) |
| [UR-02](UR-02-tenant-sync-for-flexcrm.md) | `tenant` | Composer | `6f29e3f6` | `d68d86d` | `6f29e3f6` | Опубликован; синк `flexcrm` в `P10` |
| [UR-03](UR-03-azguard-sync-and-app-scope.md) | `azguard` | Composer | `f8357d26` | `9b03ad1` | `f8357d26` | Неблокирующая; синк `flexcrm` в `P10` |
| [UR-04](UR-04-themeply-token-parity.md) | `themeply` | npm | `cd643b99` | `dbb1817` | `dbb1817` | Неблокирующая; выровнять `flexcms` на `dbb1817` |
