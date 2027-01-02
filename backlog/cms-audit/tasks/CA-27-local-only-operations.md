# CA-27. Перевести `core/operations`, `core/kernel` и конфиг на локальный режим

**Приоритет:** P1. **Зависимости:** [ADR-013](../../../docs/decisions/ADR-013-local-runtime-topologies.md), `CA-25`. **Владельцы:** `core/operations`, `core/kernel`.

## Объём

- Удалить `WireBusTransport`, ветку удалённого dispatch, Wire deadline budget, remote targets и транспортные ошибки.
- Удалить `RuntimeTopology::Distributed` и явно отвергать `FLEX_TOPOLOGY=distributed`.
- Удалить `config/topology.php`, `TopologyCompiler`, `CompiledTopology`, `TopologySection`, `CompileTopologyCommand`, `TopologyRoute` и compiled route resolver.
- Сохранить `BoxControlPlane`, `LocalBusTransport`, `OperationBusRegistrar`, `BusInTransactionGuard` и все локальные проверки прав/дедлайнов/идемпотентности.

## Приёмка

- `OperationBusTest`, `AssembledOperationParityTest`, `AssembledModularBoxTest`, `IdempotencyDraft09Test`.
- `lock-editions.php`, `package-reference.php`, `tests/Arch`.
