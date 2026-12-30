# Карта классов 05: `core/identity`, `tnt_user_profiles`, `trust`/`setup`/`system`/`extensions`

> См. [ADR-008](../../adr/ADR-008-identity-extraction-and-tenancy-collision-resolution.md), [K08](../contracts/K08-identity-and-tenancy-unification.md), [P03](../../phases/P03.md).

## 1. Вынос `core/identity` (`flexcms/identity`, `FlexCMS\Identity\`)

| Старый путь | Новый путь | Примечание |
|---|---|---|
| `packages/site/src/Models/StaffUser.php` | `core/identity/src/Models/StaffUser.php` | `password` nullable (SSO sync), guard `staff`, `__Host-staff_sid` |
| `packages/site/src/Models/Customer.php` | `core/identity/src/Models/Customer.php` | `scope_type` + `scope_id`, guard `customer`, **`__Host-customer_sid`** |
| `packages/site/src/Http/StaffPanelRequestGuard.php` | `core/identity/src/Http/StaffPanelRequestGuard.php` | Без изменений |
| `packages/site/src/AzGuard/AdminAzGuardPanelProvider.php` | `core/identity/src/AzGuard/AdminAzGuardPanelProvider.php` | Регистрация scope-адаптеров через plugin hook |
| `core/tenancy/database/migrations/tenant/2026_10_01_020240_create_sessions.php` | `core/identity/database/migrations/2026_12_30_000110_create_sessions.php` | Доступна без `core/tenancy` |

## 2. Повышение `trust`, `setup`, `system`, `extensions` и ранняя чистка `SetupSchemaCommand`
- `packages/{trust,setup,system,extensions}` → `core/{trust,setup,system,extensions}`.
- **`core/setup/src/Schema/SetupSchemaCommand.php:166-169,180-181`** чистится **в `P03`** (`InstalledVersions::getInstallPath()` + `realpath` containment + fail-closed `null`, убрать legacy `flexcms/delivery`).
- `core/extensions`: `ext_site_grants` → `ext_scope_grants`.
- `core/tenancy`: удалить **`database/migrations/tenant/2026_10_01_020200_create_users.php`**, добавить `tnt_user_profiles`, запускаться в Группе C строго **после** `flexcms/identity:tenant`.
