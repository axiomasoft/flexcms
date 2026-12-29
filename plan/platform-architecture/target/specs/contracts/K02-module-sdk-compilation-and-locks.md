# K02 · Module SDK, оффлайн-компиляция и блокировки PG 17

- **Версия:** 2.0 · **Владелец:** `core/core` (`CoreX\Modules\`) + `core/schema` (`CoreX\Schema\`)
- **ADR:** [ADR-003](../../adr/ADR-003-unified-module-sdk-and-packman-consolidation.md)
- **Спецификации:** [MODULE-SDK-SPEC.md](../../MODULE-SDK-SPEC.md), [01-sdk-and-schema-engine.md](../classes/01-sdk-and-schema-engine.md), [UR-01](../upstream-requests/UR-01-packman.md)
- **Фазы:** [P02](../../phases/P02.md), [P08](../../phases/P08.md)

## 1. Контракт оффлайн-компиляции (`flex:modules:compile`)

- Вход: список `ModuleDefinition`-классов из `DiscoverySource` (`core → official → studio → marketplace`).
- **Предусловие:** отсутствие живого соединения с БД (переменная `DB_CONNECTION` не опрашивается).
- **Выход:** атомарный файл `bootstrap/cache/flex-modules.php` (временный файл + `fsync` + `rename`).
- **Инвариант сериализации:** **0 экземпляров `Closure`** и анонимных классов — только скаляры, массивы и `class-string` (совместимо с `config:cache` и `'serializable_classes' => false`).

## 2. Матрица ошибок компиляции (fail-fast)

| Код ошибки | Условие | Поведение |
|---|---|---|
| `module_cycle_detected` | Цикл в графе `requires` | Выход != 0 с выводом точного цикла `A -> B -> A` |
| `module_version_mismatch` | Несовместимое ограничение SemVer | Выход != 0 с указанием конфликтующей пары |
| `table_prefix_collision` | Два модуля объявили одинаковый `tablePrefix` | Выход != 0 |
| `route_collision` | Два модуля заняли один HTTP-метод + нормализованный `Uri\Rfc3986\Uri` | Выход != 0 |
| `block_key_collision` | Дубликат `key` в `WithBlocks` | Выход != 0 |
| `single_slot_conflict` | Два провайдера на `Cardinality::Single` слот | Выход != 0 |
| `closure_in_manifest` | Обнаружен `Closure` в скомпилированном представлении | Выход != 0 |

## 3. Протокол блокировок жизненного цикла (PG 17)

1. **Однотранзакционный DDL / enable / disable:** `SELECT pg_try_advisory_xact_lock(hashtextextended(:lock_key, 0))` — безопасно за PgBouncer transaction pooling. При провале DDL модуль переводится в `degraded`, схема откатывается целиком.
2. **Внетранзакционный DDL / длительная операция:** аренда строки в `sys_lifecycle_locks` (TTL + heartbeat + `owner_token`). Перехват возможен только при `lease_until <= clock_timestamp()`.
3. **Группировка `SchemaSet`:** `SchemaGroupExecutor` вызывает `SchemaMigrator::migrateSets($ids, $conn)` строго отдельно для `Dedicated('control')`, `Central` и `Tenant`. Смешивание `SchemaScope` запрещено контрактом `packman/schema`.
4. **Инвалидация Octane:** каждый `enable`/`disable` инкрементирует `state_epoch`; `EnsureModuleActive` перечитывает состояние при расхождении.

## 4. `ModuleActivationGate` (fail-closed)

- Сигнатура: `check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision`.
- **Запрет:** не принимает объект пользователя (`User`/`StaffUser`).
- Отсутствие зарегистрированных политик → `deny('activation_gate_unconfigured')`.
- Любой один `deny` от любой политики → итоговый `deny`.
