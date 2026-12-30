# K07: `AppBootstrap`, гигиена процессов и профили рантайма

- **Версия:** 1.1 · **Владелец:** `flexcms/runtime` · **ADR:** [ADR-003](../../adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md), [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md)
- **Фазы:** [P05](../../phases/P05.md), [P11](../../phases/P11.md) · **Маршруты:** [J01](../../journeys/J01-classic-shared-hosting-cms.md), [J09](../../journeys/J09-flexcrm-six-cell-cutover-and-gate.md)

## 1. Профиль поведения `AppBootstrap`

| Политика | `classic` | `modular-box` | `distributed` |
|---|---|---|---|
| `pm.max_requests` | `500` | **`1` (по умолчанию)**; `N>1` только после `RequestStateLeakTest` | **`1` (строго)** |
| Laravel Octane | Разрешён (при сбросе контекста) | **Запрещён** | **Запрещён** |
| `strictBackendAffinity` | `false` (PgBouncer-safe) | `false` (или `true` без pooler) | `true` |
| `ContextRequestBoundary` | Условно по топологии | Включён | Обязателен |
| Блокировка scheduler | `database` (Redis не обязателен) | `database` или `redis` | `redis` (`alwaysOnOneServer`) |
| `ProblemExceptionHandler` | **Только API/Wire-маршруты** (не ломает HTML Filament/Livewire!) | Только API/Wire-маршруты | Все маршруты клеток |
| Нормализация `appId` | Сохраняет точный `cellId` + тест коллизии (`a-b` vs `a_b`) | То же | То же |
