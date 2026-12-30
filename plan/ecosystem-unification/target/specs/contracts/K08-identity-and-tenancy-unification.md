# K08: `core/identity`, `sessions` и расширение `tnt_user_profiles`

- **Версия:** 1.1 · **Владелец:** `flexcms/identity` · **ADR:** [ADR-008](../../adr/ADR-008-identity-extraction-and-tenancy-collision-resolution.md)
- **Фазы:** [P03](../../phases/P03.md) · **Маршруты:** [J02](../../journeys/J02-app-and-site-scope-isolation.md)

## 1. Владение таблицами

| Таблица | Владелец | Guard / Cookie | Примечание |
|---|---|---|---|
| `users` (`StaffUser`) | `core/identity` | `staff` / `__Host-staff_sid` | `name NOT NULL`, `email = lower(email)` CHECK, **`password` nullable** (SSO sync), без FK `users_department_fk` |
| `customers` (`Customer`) | `core/identity` | `customer` / **`__Host-customer_sid`** | `scope_type` + `scope_id`, UQ `(installation_id, scope_type, scope_id, email)`, без FK `customers_site_fk` |
| `sessions` | `core/identity` | Оба | Перенесена из `core/tenancy` |
| `tnt_user_profiles` | `core/tenancy` | — | Расширение пользователя SaaS (`user_id PK`, `phone`, `locale`, `department_id`, `settings`, `synced_at`, `deleted_at`) |

## 2. Порядок миграций и `SetupSchemaCommand`
- В Группе C `flexcms/tenancy:tenant` идёт **строго после** `flexcms/identity:tenant`.
- Удаляется точный путь `core/tenancy/database/migrations/tenant/2026_10_01_020200_create_users.php`.
- `SetupSchemaCommand.php:166-169,180-181` чистится сразу в `P03` (`InstalledVersions::getInstallPath()` с `realpath` containment + fail-closed `null`).
