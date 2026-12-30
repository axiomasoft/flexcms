# ADR-008: Вынос `core/identity`, `sessions` и `tnt_user_profiles`

- **Статус:** Принято (`D04` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K08](../specs/contracts/K08-identity-and-tenancy-unification.md)
- **Связанные спецификации:** [specs/ownership.md](../specs/ownership.md), [specs/ddl/01-apps-identity-and-settings-cascade.md](../specs/ddl/01-apps-identity-and-settings-cascade.md)
- **Связанные фазы:** [P03](../phases/P03.md)

## Контекст

Аудит Opus #1 подтвердил, что две таблицы `users` в `packages/site` и `core/tenancy/database/migrations/tenant/2026_10_01_020200_create_users.php` **несовместимы по колонкам** (`password` NOT NULL vs `password_hash` NULL, `installation_id`, `revoked_at` vs `deleted_at`, `lower(email)` CHECK, `phone`/`locale`/`department_id`/`synced_at`). Кроме того, `customers_site_fk` и `users_department_fk` нарушают запрет межмодульных FK, а `sessions` нужна классической CMS без `core/tenancy`.

## Решение

1. **`core/identity`** (`flexcms/identity`) становится единственным владельцем:
   - **`users`** (`installation_id`, `id PK`, `name NOT NULL`, `email varchar(191) COLLATE "C" CHECK (email = lower(email))`, nullable `password` для SSO, `mfa_*`, `is_active`, `version`, `revoked_at`, timestamps);
   - **`customers`** (`installation_id`, `scope_type varchar(32) COLLATE "C"`, `scope_id uuid`, `id PK`, `name NOT NULL`, `email`, UQ `(installation_id, scope_type, scope_id, email)`, cookie **`__Host-customer_sid`**);
   - **`sessions`** (перенесена из `core/tenancy`).
2. **`core/tenancy`** удаляет `database/migrations/tenant/2026_10_01_020200_create_users.php`, создаёт таблицу расширения **`tnt_user_profiles (user_id PK, phone, locale, department_id, settings, last_login_at, identity_source_updated_at, synced_at, deleted_at)`** и выполняется в Группе C строго **после** `flexcms/identity:tenant`.
3. Удаляются межмодульные FK `customers_site_fk` и `users_department_fk` (целостность удаления проверяется контрактами).
4. `trust`, `setup`, `system`, `extensions` повышаются в `core/*`, а `SetupSchemaCommand.php:166-169,180-181` чистится сразу в `P03` (не ждёт `P09`).

## Последствия

- **Плюсы:** нулевые коллизии DDL, полная совместимость с SSO/SaaS, чистый порядок `SchemaGroupExecutor`, cookie `__Host-customer_sid`.
- **Цена:** единый рефакторинг `Customer` и миграция `tnt_user_profiles` в `P03`.
