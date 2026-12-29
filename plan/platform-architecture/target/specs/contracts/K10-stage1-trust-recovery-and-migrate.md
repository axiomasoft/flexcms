# K10 · Stage-1, Ed25519 Trust, PITR Recovery и `SiteBundle` v2

- **Версия:** 2.0 · **Владелец:** `bootstrapper/`, `packages/{trust,setup,system,migrate}`
- **ADR:** [ADR-011](../../adr/ADR-011-delivery-decomposition-vendoring-and-lifecycle.md)
- **DDL:** [02-site-trust-setup-system.md](../ddl/02-site-trust-setup-system.md) · **Классы:** [03-site-trust-setup-system.md](../classes/03-site-trust-setup-system.md)
- **Эталонный вектор:** [recovery-and-sitebundle.json](../../golden-vectors/recovery-and-sitebundle.json)
- **Маршруты:** [J01](../../journeys/J01-stage1-install-and-editions.md), [J10](../../journeys/J10-rollback-pitr-recovery-and-migrate.md)
- **Фазы:** [P04](../../phases/P04.md), [P11](../../phases/P11.md)

## 1. Stage-1 `bootstrapper/` и zero-dep `packages/trust/src/Verify/` (`ARCH-12`)

- **Запрещены любые зависимости** от `Illuminate\*`, `Laravel\*`, `CoreX\*`, `Packman\*` — только чистый PHP 8.5 + `ext-sodium`.
- `flex-setup.php` инлайнит `FlexCMS\Trust\Verify\*`, имеет TTL **30 минут** и удаляется автоматически; `flex:doctor` возвращает `FAILURE`, если файл обнаружен в `public/`.
- **Ed25519 конверт:** ровно 4 поля `['format', 'kid', 'payloadB64', 'signatureB64']`, декодируется `CanonicalJson::decodeStrictWithShape` (запрет дублей ключей, лимиты размера/глубины). Подпись проверяется **по сырым байтам `payloadB64`** без повторной сериализации.
- **Ротация корня (`RotateTrust`):** двойная подпись (старый И новый корень подписывают идентичные байты).
- **Защита от отката (`SequenceGuard`):** независимые монотонные потоки (`entitlement`, `catalog`, `studio_release`, `trust_root`); коды результата: `NEW`, `EXACT_REPLAY`, `REGRESSION`, `CONFLICT`. Откат кода **никогда** не понижает `floor_sequence`.
- **Оффлайн-лицензия (`DR-22`):** 0 HTTP-запросов лицензирования на клиентских запросах, 0 runtime kill-switch.

## 2. Независимый кластер `control` и маркер `sys_installations`

- `IndependentControlStore::verify` читает `pg_control_system()` (`system_identifier`) на реальном соединении `control` и сверяет с `shared/proofs/topology.json` (отдельные носители и группы восстановления). Алиас того же кластера отклоняется.
- `ReadInstallationMarker::on($connection)` всегда читает с live write PDO (`useReadPdo: false`) и проверяет совпадение `deployment_id`, `account_id`, `binding_id`, `binding_generation`, `account_incarnation` и 64-hex `restore_epoch`.

## 3. Два режима отката и аварийного восстановления

| Параметр | `J8-A` (откат кода на той же БД) | `J8-B` (PITR из `B0` + WAL) |
|---|---|---|
| Цель окна | `≤ 120 с` закрытой записи | `≤ 30 мин` в изолированной среде |
| Схема | Expand-only (`N-1` работает на схеме `N`) | Восстановлена из `B0` + WAL |
| `restore_epoch` | НЕ меняется | Обязательно новая неиспользованная 64-hex строка |
| `close / drain / reopen` в `control` | Не требуется | Обязательно |
| `ReplayRestrictions` | Не требуется | Обязательно (пара `intent` + `confirmed` для каждой записи!) |
| Сверка outbox | Не требуется | Строго `GET`-only (`stale_epoch_response`, `blocked_missing_order`) |

**Строгая последовательность `J8-B`:**
1. `DatabaseScopeControl::close()` → закрыть/сверить все `outstanding`/`unknown`/`conflicting` `corex_scope_tickets` → `drain()`.
2. `VerifyRestoredSet` (непрерывность WAL, блобы `Vaulter`, каталог PG 17, манифесты).
3. `ReplayRestrictions::through` (цепочка внешнего журнала от `(restriction_position, restriction_digest)`; `confirmed` без `intent` или неизвестный владелец держит трафик закрытым; прогон владельцев `core/media` tombstones, `extensions`, `trust`, `site`/`users`).
4. `RotateRestoreEpoch::apply` (`sys_installations FOR UPDATE`, `stage = 'recovering'`).
5. `DatabaseScopeControl::reopen()` с callback, подтверждающим live `ReadInstallationMarker`.
6. `VerifyOutcomes` / `OutboxDispatcher::reconcile` (`GET`-only; при внешней квитанции для отсутствующего заказа → `blocked_missing_order`, автоматический `POST` запрещён!).

## 4. `SiteBundle` v2 (`packages/migrate`)

- Графовый самодостаточный архив: `manifest.json` (версия `2.0`, SHA-256 всех секций), `blueprints/`, `documents/`, `revisions/`, `releases/`, `media/`, `routes/`, `forms/`, `settings/`.
- При импорте `IdRemapper` переназначает `UUIDv7`, перестраивает `cms_references`, `cms_med_placements` и проверяет мультимножество ссылок до создания первого `Release`.
- Внешние импортёры (`wordpress_wxr`, `bitrix`, `commerceml_1c`) обязаны сохранять прогресс в `mig_jobs`/`mig_cursors` для возобновляемого импорта после сбоя.
