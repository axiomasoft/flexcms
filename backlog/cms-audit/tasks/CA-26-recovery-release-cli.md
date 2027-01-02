# CA-26. Вывести `Recovery` и `Release` в CLI оператора

**Приоритет:** P2. **Зависимости:** [ADR-013](../../../docs/decisions/ADR-013-local-runtime-topologies.md). **Владелец:** `core/system`.

## Объём

Сохранить `core/system/src/Recovery/` и `Release/`. Добавить тонкие команды:
- `flex:recovery:verify` → `VerifyRestoredSet`
- `flex:recovery:reconcile` → `ReconcileRecovery` (всегда возвращает `trafficAllowed=false`)
- `flex:release:reconcile` → `ReconcileRelease`

## Приёмка

- Сквозные тесты в `tests/Acceptance/Recovery` и `AssembledRecoveryOwnersTest`.
- `lock-editions.php`, `package-reference.php`, PHPStan, Pint.
