# ADR-011: Распил `delivery`/`installer`/`profiles`, поставка и восстановление

- **Статус:** Принято (v2)
- **Связанные контракты:** [K10](../specs/contracts/K10-stage1-trust-recovery-and-migrate.md), [K01](../specs/contracts/K01-monorepo-editions-and-arch-guards.md)
- **Связанные спецификации:** [02-site-trust-setup-system.md](../specs/ddl/02-site-trust-setup-system.md), [03-site-trust-setup-system.md](../specs/classes/03-site-trust-setup-system.md)
- **Связанные маршруты:** [J01](../journeys/J01-stage1-install-and-editions.md), [J10](../journeys/J10-rollback-pitr-recovery-and-migrate.md)
- **Связанные фазы:** [P02](../phases/P02.md), [P04](../phases/P04.md), [P11](../phases/P11.md)

## Контекст

`packages/delivery` (128 файлов в `src/`), `installer/` (37 PHP-файлов) и `profiles/` (16 файлов, включая `schema-map.json` на 3.2 МБ) смешали в одном месте шесть разных областей ответственности: универсальный движок PG-схем, автономный Stage-1 установщик без Laravel, криптографическую верификацию Ed25519/оффлайн-лицензии, Stage-2 установку в БД, управление релизами/здоровьем и аварийное PITR-восстановление.

## Решение

1. **Полная декомпозиция на 6 чётких владельцев (ликвидация `packages/delivery`, `installer/`, `profiles/`, `tools/schema/`):**
   - **`core/schema` (`CoreX\Schema\`):** 20 универсальных PG-классов из `delivery/Schema/` + 6 исключений + `SchemaGroupExecutor` (выделяется в [P02](../phases/P02.md)).
   - **`bootstrapper/` (`FlexCMS\Bootstrapper\`):** Stage-1 автономный установщик из `installer/` (0 зависимостей от Laravel/`CoreX`/`vendor/`, только PHP 8.5 + `ext-sodium`, инлайнит `FlexCMS\Trust\Verify\*`, `ARCH-12`, автоудаление `flex-setup.php` по TTL 30 мин).
   - **`packages/trust` (`FlexCMS\Trust\`):** `delivery/Trust/*` (29 ф.) + 4 клиента из `installer/` (`ActivationClient`, `CatalogClient`, `PrivateState`, `SecretScrubber`); дубль `ArtifactVerifier` удаляется. Выделенный подкаталог `src/Verify/` — **zero-dep** (`CanonicalJson`, `EnvelopeVerifier`, `BlockDataVerifier`, `ReceiptVerifier`, `ReleaseVerifier`, `RotateTrust`, `SequenceGuard`). Оффлайн-проверка Ed25519 по сырым байтам, **никаких HTTP-запросов лицензии на клиентских запросах и никакого runtime kill-switch**.
   - **`packages/setup` (`FlexCMS\Setup\`):** `delivery/Installation/*` + 4 Stage-2 файла из `installer/` (`Setup`, `SetupActivationFlow`, `SetupStepRunner`, `SharedConfiguration`) + `SetupStepContributor` + `stp_steps`.
   - **`packages/system` (`FlexCMS\System\`):** `delivery/Release/*` (20 ф.: `CurrentPointer`, `WriteBarrier`, `HealthProbeContributor`, `flex:doctor`) + `delivery/Recovery/*` (28 ф.: `VerifyRestoredSet`, `ReplayRestrictions`, `RotateRestoreEpoch`, `RecoverRoute`, `VerifyOutcomes`) + `sys_installations` (singleton) + `sys_restrictions`.
   - **`editions/` + `config/platform/` + `extra/sources.json`:** заменяют `profiles/` (генерируемые артефакты уходят в `build/manifests/` и `bootstrap/cache/` в `.gitignore`).

2. **Два строго различных режима отката (инвариант Wave 1):**
   - **J8-A (откат кода на той же БД, `< 120 с`):** короткий `WriteBarrier`, expand-only совместимая схема (`N-1` читает/пишет схему `N`), автономный `EmergencySwitch` без Laravel. **Без смены `restore_epoch`, без `close/drain/reopen`, без `down()` миграций, без понижения `SequenceGuard`.**
   - **J8-B (PITR-восстановление из `B0` + WAL, `< 30 мин`):** строгий протокол:
     1. `DatabaseScopeControl::close()` → сверить все `outstanding`/`unknown`/`conflicting` `corex_scope_tickets` → `drain()`.
     2. `VerifyRestoredSet` (непрерывность WAL, блобы `Vaulter`, схема, манифесты).
     3. `ReplayRestrictions::through` (цепочка внешнего журнала от `(restriction_position, restriction_digest)`, обязательная согласованная пара `intent` + `confirmed` по каждому изменению, идемпотентный повтор по владельцам: `core/media` tombstones, `extensions`, `trust`, `site`/`users`).
     4. `RotateRestoreEpoch::apply` (новая неиспользованная 64-hex `restore_epoch` под `sys_installations FOR UPDATE`, старая навсегда в `control.corex_scope_routes.used_epochs`).
     5. `DatabaseScopeControl::reopen()` с колбэком проверки живого маркера.
     6. `VerifyOutcomes` / `OutboxDispatcher::reconcile` (строго `GET`-only; запоздалые ответы от `e1` отвергаются как `stale_epoch_response`; расхождение WAL → `blocked_missing_order`).

3. **Графовый `SiteBundle` v2 и внешние миграции в `packages/migrate` ([P11](../phases/P11.md)):**
   - Не натягивается на плоский табличный `core/import-export`.
   - Обслуживает перенос между установками (`SiteBundle` v2) и внешние импортёры (WordPress WXR, 1C-Bitrix, 1C CommerceML) с таблицами `mig_jobs`/`mig_cursors` и чекпоинтами.

## Последствия

- **Плюсы:** нулевой монолит `delivery`, чистый zero-dep Stage-1 (`ARCH-12`), оффлайн-лицензирование без runtime SPOF, доказанная защита от «воскрешения» отозванных прав и повторных заказов при PITR.
- **Цена:** обязательная поддержка независимого `control` кластера (`pg_control_system()` против `shared/proofs/topology.json`) для режима полного PITR-восстановления.
