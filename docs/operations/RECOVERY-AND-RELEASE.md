# FlexCMS Operations, Recovery & Release Playbook

## Перенос страницы и повтор запретов

Для этой версии не нужны DDL, миграция пользовательских данных или обновление библиотек. Меняются формы квитанций и заявок. До первой записи зафиксируйте SHA, совместимые версии, доступные резервные копии, ID заданий, издателей, активные головы и независимые списки запретов. На время перехода закройте вход на origin и CDN, выдачу из статических каталогов и прямое чтение хранилища. Остановите писателей, очередь, планировщик и автоматические отправки. Проверьте блокировку извне. Одного закрытия маршрута control недостаточно.

1. До нового хеша `sharedDocumentIds` обновите всех читателей выпуска. Исторические хеши не переписывайте. Задайте установку до загрузки провайдеров, затем определяйте App и сайт. Не возобновляйте старые задания по курсору без полной карты ID.
2. Завершите старые вкладки редактора, сверьте команды с неизвестным результатом. Исключите одновременную работу разных версий. Последний ключ SEO может конфликтовать при переходе в обе стороны. Обновите все реализации AssetManager и читателей квитанций `p1`. Сверьте старые подтверждения, прямые оригиналы и копии в `/files/`, `/media/p/`, объектном хранилище и CDN. Уберите открытые копии после документирования владельцев и сохранения закрытой резервной копии. Сбросьте CDN. Проверьте отказ на старом адресе, на пересчитанном пути и при запросе с ETag.
3. Проверьте ранее выполненные [импорты V2](../packages/bundle.md) по независимому журналу. Не выводите права из категории, публичного флага или отсутствия отзыва в ZIP. Старые импорты не меняются сами. Изолируйте спорные копии, проверьте историю документа, версию файла, все ссылки на общий blob и запреты по месту и целому файлу. Отзывайте на конкретной установке и сайте, без физического удаления чужого blob. Незавершённые старые задания сверяйте вручную. Не переписывайте их контрольные точки. Погасите прежние заявки Workflow и запросите новые для проверенного состояния.
4. Обновите CLI, FPM и воркеры вместе, пересоберите реестры модулей, блоков, операций и маршрутов, перезапустите процессы. Проверьте вход, отказ ограниченной роли, guest SSR, превью и прямой GET. Обновление читателей до первой записи касается также формата `flexcms.page-text.v1`, `privateCheckpoint`, курсора `policy` и контекста одобрений. Старый читатель может отвергнуть задание и одновременно оставаться способным создать опасное новое. Не запускайте старые писатели даже при таком отказе.

Откат выпуска создаёт следующий выпуск с повторной проверкой прав. Восстановление мягко удалённого файла не снимает отзыв. При возврате данных из резервной копии запрет мог исчезнуть вместе со строкой. Оставляйте все внешние пути закрытыми до сверки и отдельного допуска оператора.

- Ещё до инцидента организуйте независимую фиксацию намерения и подтверждения отзыва и отдельный доверенный источник запретов DAM. `markRevoked` и `RevokeAsset` не записывают автоматически обе внешние истории. Контролируйте полноту, эпохи, контрольные точки и актуальность из другого домена отказа. При неизвестной полноте оставьте доступ закрытым.
- Проверьте восстановленный набор, физическую привязку и журнал от доверенной начальной точки, включая состояние запретов до неё. Заблокируйте конкурентных писателей на всё время сверки. `ReplayRestrictions` повторно применяет идемпотентные запреты даже до курсора. Для `use` и `source` обработчик Media закрывает размещения. Намерение без подтверждения оставляет запрет и блокирует завершение. При пропуске, повреждении цепочки, недоступном или изменившемся журнале остановите допуск. Сверьте результат операции и запись владельца до подтверждения. Не дописывайте фиктивное подтверждение.
- Для оригинала и предпросмотра выполните `flex:media:replay-tombstones --installation=<uuid> --epoch=<epoch> --source=<json>` по каждой исходной эпохе. Фильтр пропускает строки другой эпохи. Сравните ожидаемые ID и число записей с независимым источником, проверьте запреты на файлах и второй идемпотентный прогон. Нулевые счётчики возможны и при неполном файле. Они не разрешают доступ.
- Сохраните резервирование новой эпохи для повторного запуска после сбоя. В штатной сверке `rebind` может успеть открыть control раньше `advanceEpoch`. При отказе между этими шагами сохраните внешнюю изоляцию, проверьте ревизию control, маркер и журнал, повторно закройте маршрут перед продолжением. Даже `CONTINUE_RECONCILIATION` оставляет `trafficAllowed=false`. Сверьте фактические побочные действия, запреты и выдачу до ручного допуска. Если источник запретов недоступен, допуск запрещён.

После первой новой записи простой возврат бинарников небезопасен. Для отмены остановите запись и выдачу, сверяйте команды и события, используйте совместимый исправленный комплект либо восстановите согласованный набор с повторным применением всех более поздних запретов. На каждом затронутом сайте проверьте HTML без ссылки, отказ для старого размещения, отсутствие обхода через статику и прежнюю эпоху, доступность независимого разрешённого изображения у соседа.

## 1. Two-Cluster Database Topology & Off-DB State

Production deployments separate transactional application state from control/audit state across **two physically distinct PostgreSQL 17 clusters** (verified via `pg_control_system().system_identifier`):

- **`app` cluster:** CMS content, releases, media metadata, SEO revisions, forms, chat, runtime apps, and outbox events.
- **`control` cluster:** `scp_routes`, `scp_tickets`, `scp_provider_observations`, `restore_epoch`, and the external `RestrictionJournal` (revocation ledger that survives `app` PITR restores).
- **Off-DB durable files:**
  - `shared/proofs/topology.json` — pinned `systemIdentifier`, `database`, and `recoveryGroup` for `app` and `control` (`IndependentControlStore` fails closed if `control` aliases `app`).
  - `shared/studio/` — studio customization tree (persists autonomously even after update subscription expires; perpetual `runGrant` is decoupled from `updatesUntil`, with zero PHP encoders on customer VPS).
  - `bootstrap/cache/flex-modules.php` — offline-compiled module manifest.
  - `bootstrap/cache/flex-topology.php` — global `RuntimeTopology` and compiled `OperationBus` route table.
  - `bootstrap/cache/flex-admin-assets.php` — compiled AdminKit asset manifest with SRI digests.

---

## 2. Code Rollback vs PITR Disaster Recovery

### A. Code Rollback (Write Pause ≤ 120 s)
Confirm that the target reader understands every persisted release format before reverting code. An additive SQL migration alone cannot establish compatibility.

**Publication manifest rollout.** Pause publication, drain the previous workers and update every HTTP, CLI and queue reader before enabling writers that emit `sharedDocumentIds`. Verify a historical release and its hash. The current reader preserves the canonical bytes of releases without this field. Once a new manifest has been persisted, an older reader will omit the field when computing the digest and reject it. Keep a rollback build with the current reader or deploy a forward correction. Never rewrite a release or its stored hash to permit a downgrade.

For a compatible rollback, proceed as follows.
1. Keep `WriteBarrier` closed (`503` on mutations).
2. Run `EmergencySwitch` to repoint the active release symlink to the previous verified Ed25519-signed release.
3. Reload `php-fpm` and queue workers.
4. Verify domain records remain intact, `restore_epoch` is **unchanged**, and `SequenceGuard` floor is **never** lowered.
5. Reopen `WriteBarrier` once `php artisan flex:doctor` and readiness probes pass.

### B. Physical PITR Recovery (RTO ≤ 30 min)
Used when the `app` PostgreSQL cluster must be restored to an earlier point in time:
1. Close ingress / keep `WriteBarrier` active and drain all writers/workers.
2. Verify restored cluster topology with `VerifyRestoredSet` (checks `topology.json`, `system_identifier`, and WAL continuity — halts on WAL gaps).
3. Rotate `restore_epoch` (`e1 → e2`) on the `control` cluster so in-flight jobs carrying `e1` fail fast with `stale_epoch_job`, and invalidate stale caches, sessions, and leases.
4. Replay the external two-phase `RestrictionJournal` (`intent` + `confirmed`; **confirmed-without-intent halts recovery**) AND run `php artisan flex:media:replay-tombstones` so revoked media and disabled extensions remain blocked (`410 Gone`) after rollback.
5. Reconcile external outbound receipts via **`GET`-only** `VerifyOutcomes` (zero replayed `POST`s; messages exceeding 3 delivery attempts move to `available_at = 'infinity'` / `needs_review`).
6. Reopen traffic **only** after explicit `OperatorApproval`.

---

## 3. Outbox & Wire Delivery Protocol (`core/outbox` + `core/wire`)

- **`ClassicOutboxDriver` (`classic` / `modular-box`):** stores events in `sys_outbox_events` with ordered stream delivery, lease expiration/reaping, after-`COMMIT` wakeup hints, and consumer deduplication via `sys_outbox_receipts`.
- **`PartitionedPgOutboxDriver` (`distributed` / `modular-box`):** daily partitioned tables, DirtySet fan-out, `FencedConsumer`, `WorkerLeaseManager`, and `IntentWorker` for crash-safe remote effects.
- **`WireCommandStore` (`core/wire`):** portable PostgreSQL 17+ SQL idempotency ledger with non-blocking `pg_try_advisory_xact_lock`, InitPlan RLS, RFC 8785 JCS canonicalization, and advisory-locked `purge()`.

---

## 4. Deterministic 3-Edition Releases & Signed `platform-dist`

Three offline editions are maintained inside this repository (optional external products and adapters live in separate Composer repositories):

| Edition | License | SaaS Tenancy | External Products | Notes |
|---|:---:|:---:|:---:|---|
| `editions/platform-core` | `MIT` | 0 (`tenant-laravel` only for contracts) | 0 | Foundation/platform subset for downstream consumers |
| `editions/cms` | `proprietary` | 0 | 0 | Core CMS + built-in `seo`, `forms`, `bundle` |
| `editions/agency` | `proprietary` | 0 | 0 | Core CMS + `symfony/yaml` for multi-site agency workflows |

Signed distribution bundles are built hermetically from `git archive <commit>` and verified offline:
1. Build (unsigned determinism check): `php tools/release/build-platform-dist.php --source-commit=HEAD --mode=build --output=<dir>`
2. Sign & build (`ECO_SIGNING_KEY` / `trust/keys.json`): `php tools/release/build-platform-dist.php --source-commit=HEAD`
3. Verify: `php tools/release/verify-platform-dist.php --dir build/platform-dist --profile=pipeline`
