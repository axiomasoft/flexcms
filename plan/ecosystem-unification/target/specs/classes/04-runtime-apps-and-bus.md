# Карта классов 04: `core/runtime`, `rt_apps`, `OperationBus` и `CascadeSettingsStore` (v3.2)

> См. [ADR-003](../../adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md), [ADR-006](../../adr/ADR-006-typed-app-and-module-settings-cascade-dto.md), [K03](../contracts/K03-app-descriptor-and-site-separation.md), [K04](../contracts/K04-location-transparent-operation-bus.md), [K07](../contracts/K07-runtime-bootstrap-and-hygiene.md), [P05](../../phases/P05.md).

## 1. Ключевые классы `core/runtime` и `core/operations`

| Класс | Действие / сигнатуры / изменения |
|---|---|
| `FlexCMS\Foundation\Context\ExecutionContext` | Добавить обязательный **`public string $appId`**. Обновить все 6 вызовов (`core/dam/src/Gc`, `packages/media/src/Delivery`, `core/setup/src`, `packages/publication/src`, `products/store/cms-bridge/src/Adapters`). В `fromScalarProjection()` — fallback на default-app инсталляции на 1 релизное окно (для уже запланированных задач). |
| `FlexCMS\Runtime\Enums\RuntimeTopology` | `Classic`, `ModularBox`, `Distributed` — глобально на инсталляцию. |
| `FlexCMS\Runtime\Apps\AppDescriptor` | `(appId, slug [DNS+wire-safe <=48], title, isolationMode, modules, settingsDtoClass, isActive)` — без per-app `topology`. |
| `FlexCMS\Runtime\Bootstrap\AppBootstrap` | **Создать** (`ContextRequestBoundary` по топологии; scheduler lock `database` по умолчанию в `Classic`; RFC 9457 строго на API/Wire-маршрутах; тест коллизии `slug` `a-b` vs `a_b`). |
| `FlexCMS\Runtime\Operations\OperationPipeline` | **Оборачивает** живые `DefaultOperationInvoker` / `IdempotentOperationInvoker` (`Tx0 → Tx1 → Tx0-post`). На вложенном `local`-хопе пропускает Tx0-ассерт. В `modular-box` переключает **`SET LOCAL ROLE <prefix>_runtime`** строго первой командой внутри **`TenantSqlTransaction::run` (Tx1)** — никогда в Tx0! |
| `FlexCMS\Operations\OperationBus` | **`dispatch(OperationInvocation $invocation, ExecutionContext $exec, ?string $idempotencyKey = null)`** (`JsonSchemaValueObject` удалён). Защищён **`BusInTransactionGuard`** (код **`bus_in_transaction`**, `409`; `WireInTransactionException` удалён). В `core/operations` интерфейс `OperationInvoker` перевязан на адаптер поверх `OperationBus` → MCP `GuardedToolInvoker` работает через шину. |
| `FlexCMS\Runtime\Topology\TopologyCompiler` | Ключ маршрута — **`wire:<appSlug>`**. Проверяет `#[AllowInTransaction]` (только `local` во всех профилях!), пишет скалярный `bootstrap/cache/flex-topology.php`. |

## 2. Безопасность `CascadeSettingsStore` (`core/foundation`)
- `global` верхний уровень, `scope_key varchar(128) COLLATE "C"`, `SettingsScopeHierarchy`.
- Уникальный индекс `sys_settings_key_uq` и `ON CONFLICT` включают **`COALESCE(scope_key, '')`**.
- Перед добавлением `sys_settings_no_secret_autoload_ck` выполняется `UPDATE sys_settings SET autoload = false WHERE is_secret AND autoload`.
- Флаги `is_secret` / `public_safe` **строго из `SettingsSchemaRegistry`**.
- `XChaCha20-Poly1305` `$enc`-конверт с AAD + команда `flex:settings:rotate-secrets`.
- `forGuest` применяется **после** резолва; 64 КБ бюджет считается по `octet_length` объединённого payload под `pg_advisory_xact_lock`.
- Добавлены `forget()` и `expectedVersion`; исправлен `gmdate('...u')`.
