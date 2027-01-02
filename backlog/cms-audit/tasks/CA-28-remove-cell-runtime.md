# CA-28. Удалить cell bootstrap и Wire-проекцию из `core/runtime` и `core/testing`

**Приоритет:** P1. **Зависимости:** `CA-27`. **Владельцы:** `core/runtime`, `core/testing`.

## Объём

- Удалить `core/runtime/src/Wire/`, `Bootstrap/CellRuntimeBindings`, `Tenancy/Cell*`, `ScopeBindingValidator`, cell admission/selection, distributed queue registration, cell entitlement, Wire HTTP projection, partitioned readiness diagnostics.
- Вынести `DirtySet\RuntimePoisonedException` в `core/runtime` (сохранив exit code 75).
- Удалить `ServiceComponentTestCase` из `core/testing`; сохранить `ModuleTestCase`, `ProvisioningScenarioTestCase`, `RuntimeSchemaSets`, `rt_apps`, `rt_app_module_bindings`.
- Заменить cell fixture в `tools/performance/composition.php`.

## Приёмка

- `AssembledModularBoxTest`, `TenantSqlTransactionTest`, `AppSiteBackfillAndRoutingTest`, `EditionCompositionBindingsTest`.
