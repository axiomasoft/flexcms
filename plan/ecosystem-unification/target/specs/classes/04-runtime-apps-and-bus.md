# Карта классов 04: `core/runtime`, `rt_apps`, `OperationBus` и `CascadeSettingsStore`

> См. [ADR-003](../../adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md), [ADR-006](../../adr/ADR-006-typed-app-and-module-settings-cascade-dto.md), [K03](../contracts/K03-app-descriptor-and-site-separation.md), [K04](../contracts/K04-location-transparent-operation-bus.md), [K07](../contracts/K07-runtime-bootstrap-and-hygiene.md), [P05](../../phases/P05.md).

## 1. Ключевые классы `core/runtime` и `core/operations`

| Класс | Сигнатуры / изменения |
|---|---|
| `FlexCMS\Foundation\Context\ExecutionContext` | Добавить обязательный **`public string $appId`** (`toScalarProjection`, `fromScalarProjection`, `toArray`, `equals`). |
| `FlexCMS\Runtime\Enums\RuntimeTopology` | `Classic`, `ModularBox`, `Distributed` — глобально на инсталляцию. |
| `FlexCMS\Runtime\Apps\AppDescriptor` | `(appId, slug [DNS-safe], title, isolationMode, modules, settingsDtoClass, isActive)` — без per-app `topology`. |
| `FlexCMS\Runtime\Bootstrap\AppBootstrap` | `ContextRequestBoundary` по топологии; scheduler lock `database` по умолчанию в `Classic`; RFC 9457 строго на API/Wire-маршрутах; тест коллизии `appId` (`a-b` vs `a_b`). |
| `FlexCMS\Runtime\Operations\OperationPipeline` | **Единственный** исполнитель (`Tx0 → Tx1 → Tx0-post`). `LocalOperationExecutor` оборачивает его. В `modular-box` переключает `SET LOCAL ROLE <prefix>_runtime` на каждом хопе. |
| `FlexCMS\Operations\OperationBus` | `dispatch(string $operationId, JsonSchemaValueObject $input, OperationContext $ctx, ?string $idempotencyKey = null)` (+ опц. `send()` без `#[\NoDiscard]` если нужно). Защищён **`BusInTransactionGuard`**. |
| `FlexCMS\Runtime\Topology\TopologyCompiler` | Проверяет `#[AllowInTransaction]` (только `local` во всех профилях!), пишет скалярный `bootstrap/cache/flex-topology.php`. |

## 2. Безопасность `CascadeSettingsStore` (`core/foundation`)
- `global` верхний уровень, `scope_key varchar(128) COLLATE "C"`, `SettingsScopeHierarchy`.
- Флаги `is_secret` / `public_safe` **строго из `SettingsSchemaRegistry`**.
- `XChaCha20-Poly1305` `$enc`-конверт с AAD + команда `flex:settings:rotate-secrets`.
- `forGuest` применяется **после** резолва; 64 КБ бюджет считается по `octet_length` объединённого payload под `pg_advisory_xact_lock`.
- Добавлены `forget()` и `expectedVersion`; исправлен `gmdate('...u')`.
