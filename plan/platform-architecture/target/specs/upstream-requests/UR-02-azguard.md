# UR-02: `azguard` — настраиваемый `SchemaScope` для `SchemaSetProvider`

- **Upstream-репозиторий:** `/home/vostrikov/projects/packages/azguard` (текущий пин: `2.0.0` @ `785bed48`)
- **Статус:** Неблокирующая (host-fallback — `CoreX\Schema\SchemaGroupExecutor`)
- **Связанные фазы:** [P02](../../phases/P02.md), [P03](../../phases/P03.md), [P09](../../phases/P09.md)

## Что ALREADY есть (не запрашивать!)
- Полноценный RBAC/grants/roles/scopes/audit движок (`azguard/{core,scopes,audit,filament}`).
- `AzGuard\Filament\AzGuardPlugin` с нативным обнаружением `PackmanFilamentServiceProvider` и отсутствием конфликта хуков.
- `AzGuard\Scopes\ModelAssignmentScopeDefinition` + `AssignmentScopeMembership`.
- `AzGuard\Filament\Concerns\Authorizes{Resource,Page,Widget,RelationManager}` (оборачивают трейты `Packman`).

## Точечный запрос в upstream

1. **Конфигурируемый `SchemaScope`:** сейчас `AzGuard\Schema\AzGuardSchemaSets` (`azguard/core:azguard-storage`) и `AzGuard\Audit\Schema\AuditSchemaSets` (`azguard/audit:azguard-audit-log`) жёстко возвращают `SchemaScope::Central`. Для SaaS schema/DB-per-tenant развёртывания желательно разрешить конфигурацию `config('azguard.schema.scope')` (`central | tenant`) для обоих провайдеров.
2. **Опционально — не-Eloquent субъекты:** если когда-нибудь потребуется авторизовать в `AzGuard\Filament` не-Eloquent `Authenticatable`, в `FilamentContext::subject()` (строка 304) следует делегировать к `ModelSubjectResolver` / `Panel::$subjectResolver`. *(В `flexcms` v2 эта доработка НЕ нужна, так как `StaffUser` является нативным Eloquent `Model`!)*

## Fallback в монорепо до выхода upstream-релиза
`CoreX\Schema\SchemaGroupExecutor` прогоняет `SchemaSet`-наборы строго отдельными вызовами `migrateSets()` по `SchemaScope` (`Dedicated('control')` → `Central` → `Tenant`), поэтому жёсткий `SchemaScope::Central` полностью совместим с коробочным и per-tenant-DB SaaS.

## Критерий закрытия
- Тест `AzGuardSchemaScopeConfigTest` проверяет оба режима (`central` и `tenant`) на PG 17 без нарушения обратной совместимости.
