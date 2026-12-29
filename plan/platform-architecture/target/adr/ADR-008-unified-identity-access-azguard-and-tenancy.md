# ADR-008: Единая идентичность, `AzGuard` и изоляция `tenant/postgres`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K03](../specs/contracts/K03-execution-context-tenancy-and-octane.md), [K04](../specs/contracts/K04-identity-azguard-and-host-security.md)
- **Связанные спецификации:** [01-core-access-tenant-control.md](../specs/ddl/01-core-access-tenant-control.md), [02-core-context-access-ops-tools.md](../specs/classes/02-core-context-access-ops-tools.md), [06-admin-filament-azguard.md](../specs/classes/06-admin-filament-azguard.md)
- **Связанные заявки upstream:** [UR-02](../specs/upstream-requests/UR-02-azguard.md)
- **Связанные маршруты:** [J06](../journeys/J06-azguard-admin-rbac-and-isolation.md)
- **Связанные фазы:** [P03](../phases/P03.md), [P04](../phases/P04.md), [P09](../phases/P09.md)

## Контекст

Аудит реального кода вскрыл три фундаментальные причины технического долга в безопасности:
1. **`corex/access` (56 файлов)** содержит **параллельный RBAC/матричный движок** (`aut_roles`, `aut_role_matrix`, `aut_role_assignments`, `aut_direct_grants`, `MatrixPanel`, `MatrixPolicy`, `MatrixPermissions`, `ScopePredicate`, `DatabaseRoleAdministration`), который обходит `AzGuard` через фиктивную панель `'corex-matrix'`.
2. **`AzGuard\Filament\AzGuardPlugin`** в текущем `AdminPanelProvider.php` выключен (`enforce(false)`, все 6 ресурсов отключены) в первую очередь потому, что `FlexCMS\Sites\Auth\SiteUser` — это `final readonly class`, а **`AzGuard\Filament\Internal\Authorization\FilamentContext::subject()` (строка 304) жёстко требует `$user instanceof Model && $user instanceof AzGuardSubject`**.
3. **Реальный `extra/vendors/tenant/php/postgres`** — это **schema/DB-per-tenant** движок (`PostgresSchema`, `SchemaSearchPath`, `PostgresLifecycle`, `PgDumpArchiveStore`, `RecoveryOperator`, `RuntimePostgresBindingVerifier`, 8 таблиц `tenant_pg_*`), а не shared-table RLS.

## Решение

1. **Нативная модель `StaffUser` + `Site` под `AzGuard` и `AzGuard\Scopes`:**
   - Таблица **`users`** (сотрудники панели, guard `staff`, cookie `__Host-staff_sid`) и отдельная таблица **`customers`** (покупатели витрины, guard `customer`, cookie `storefront_sid`) — полное разделение аутентификации (`DR-26`).
   - **`StaffUser extends Authenticatable implements FilamentUser, AzGuardSubject`** (Eloquent `Model`!) — удовлетворяет `AzGuard\Filament\Internal\Authorization\FilamentContext::subject()`, `PanelUser::of()`, `PanelAdmission::admit()` и `EnterPanel` **100% нативно без единого патча в `extra/vendors/azguard`**.
   - **`Site extends Model`** + **`ModelAssignmentScopeDefinition::make(Site::class)`** + **`SiteMembership implements AssignmentScopeMembership`** (`azguard/scopes`) — штатный multi-site скоуп ролей и прав прямо в `azguard/core` (`azg_*` + `azg_audit_log`).
   - В `AdminPanelProvider`: `AzGuardPlugin::make()->guardPanel('admin')->enforce(true)` с включёнными редакторами `roles`, `roleGrants`, `permissionGrants`, `permissions`, `panels`, `doctor` и append-only аудитом `azguard/audit`.

2. **Сжатие `core/access` с 56 до ~18 файлов:**
   - **Удалить 36 файлов дубля:** весь `Matrix*`, `MatrixPermissions`, `DirectGrantLookup`, `ScopePredicate`, `Matrix/*`, `Roles/*` (`aut_*` таблицы ликвидируются полностью).
   - **Оставить тонкий мост (~18 файлов):** `Principal` (`PrincipalKind`: `Staff`, `Customer`, `Guest`, `ApiKey`, `Service`, `AiAgent`), единственный `GuestPrincipal`, тринарный `#[\NoDiscard]` `AccessDecision`, `AccessChecker` (прямой делегат в `AzGuard::panel()`), `FieldAccessProjector` (`ScopedFieldPolicy`), `RecordVisibilityScope`, `ModuleManifestPermissionSource` (в `AzGuard\Sources`).

3. **Реальная модель изоляции `ExecutionContext` и `tenant/postgres` (решение A4):**
   - `CoreX\Context\ExecutionContext` (`final readonly class`) оборачивает реальный **`Tenant\Tenant::run(Selection, Purpose, Closure)`**:
     - `single_site` / `multi_site` (коробка) → **`Tenant\Enums\IsolationMode::Single`** (0 SQL overhead, `core/tenancy` НЕ загружается!).
     - `saas` (выделенные клиенты) → **`Tenant\Enums\IsolationMode::Tenant`** поверх реального **`tenant/postgres`** (`SchemaSearchPath` [всегда `pg_temp` последним], `PostgresLifecycle`, `PgDumpArchiveStore`, `RecoveryOperator`, `RuntimePostgresBindingVerifier` с Ed25519 маршрутом и `public.tenant_binding`).
     - Управляющий контур → **`Tenant\Enums\IsolationMode::Central`** + независимый кластер `control` (`corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations`).
   - Никакой самодельный shared-table PG RLS поверх `tenant/postgres` не вводится.
   - `config/corex-context.php` выбирает профиль `single_site | multi_site | saas`.
   - Octane/очередь безопасность: `try/finally` восстановление `FrameToken`, `Context::dehydrating()`/`hydrated()`, обязательный `DB::forgetRecordModificationState()`, запрет `octane` Swoole-table cache store для контекстных данных, все ключи кэша `t:{tenant}:s:{site}:l:{locale}:c:{channel}:*`.
   - Замечание по `SchemaScope`: `azguard/*:azguard-storage` и `azguard/audit:azguard-audit-log` объявляют `SchemaScope::Central`, поэтому прогоняются `SchemaGroupExecutor` отдельной группой до `Tenant`-наборов ([UR-02](../specs/upstream-requests/UR-02-azguard.md)).

4. **Защита от `Host-Header Injection` (`packages/site`):**
   - `TrustProxies` читается только из `config/trustedproxy.php` (не `env()` в `withMiddleware()`).
   - Динамический `TrustHosts` + таблица `site_bindings` (Longest-Specific-Match через PHP 8.5 `Uri\Rfc3986\Uri`).
   - Неизвестный `Host` в prod возвращает **`421 Misdirected Request`** (или `400`) — никогда не откатывается к Primary Site.

## Последствия

- **Плюсы:** полностью рабочая нативная интеграция `AzGuard` и `AzGuard\Filament` без хаков и без правок вендоров, -36 файлов и -4 лишние таблицы в `core/access`, честное использование реального `tenant/postgres` для SaaS и нулевой overhead `IsolationMode::Single` для коробки.
- **Цена:** Eloquent `StaffUser` и `Site` вместо readonly `SiteUser`, строгая группировка `SchemaGroupExecutor` (`Dedicated` → `Central` → `Tenant`).
