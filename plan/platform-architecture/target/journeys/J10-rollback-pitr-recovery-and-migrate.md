# J10 · `J8-A` откат кода, `J8-B` PITR-восстановление и `SiteBundle` v2

- **Контракты:** [K10](../specs/contracts/K10-stage1-trust-recovery-and-migrate.md)
- **Эталон:** [recovery-and-sitebundle.json](../golden-vectors/recovery-and-sitebundle.json) · **Фазы:** [P11](../phases/P11.md), [P12](../phases/P12.md)

## Пошаговый сценарий

### Часть A: Откат кода на той же БД (`J8-A`)
1. На рабочей схеме `N` оформить заказ №2.
2. Попытаться переключиться на релиз `N+1` с намеренной ошибкой readiness-проверки.
3. Откатить указатель `CurrentPointer` обратно на `N` через `WriteBarrier`.
4. Убедиться, что заказ №2 доступен, `restore_epoch` **НЕ менялась**, `SequenceGuard` **НЕ понижался**, окно закрытой записи **≤ 120 с**.

### Часть B: PITR-восстановление (`J8-B`)
1. Снять базовый снимок `B0`, после него зафиксировать отзыв ассета в `core/media` (`med_tombstones`) и заказ №3 в `FlexStore` (`e1`).
2. Восстановить изолированную копию `B0` + WAL до точки после заказа №3.
3. Выполнить строгую цепочку: `control.close()` → сверка билетов → `control.drain()` → `VerifyRestoredSet` → `ReplayRestrictions::through` (с парой `intent` + `confirmed` + `corex:media:replay-tombstones`) → `RotateRestoreEpoch` (`e1 → e2`) → `control.reopen()` → `VerifyOutcomes` (`GET`-only).
4. Проверить: заказ №3 сохранён, отозванный ассет возвращает `410`, старая эпоха `e1` навсегда в `control.corex_scope_routes.used_epochs`.

### Часть C: Графовый `SiteBundle` v2 и внешние импортёры
1. Экспортировать сайт `s1` в `SiteBundle` v2, импортировать в чистый сайт `s2`.
2. Сверить переназначенные `UUIDv7`, мультимножество `cms_references`, маршруты `pub_routes` и `cms_med_placements`.
3. Прервать `WordPressWxrImporter` на 50% и возобновить по `mig_cursors` — 0 дублей записей.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `SameClusterControlRejected` | Подменить `control` алиасом на кластер `app` | `IndependentControlStore` отклоняет | Ложная независимость control |
| `StaleEpochResponse` | Запоздалый подписанный ответ внешнего приёмника для `e1` | Отвергнут (`stale_epoch_response`) | Запись старой эпохи в `e2` |
| `WalGapBlocked` | Внешняя квитанция на заказ, отсутствующий в БД | `blocked_missing_order`, трафик закрыт, **0 автоматических POST** | Повторная продажа / потеря заказа |
| `MissingIntentPhase` | Запись `confirmed` без `intent` в журнале ограничений | Восстановление остановлено, трафик закрыт | Неполный повтор отзывов |
| `RevokedAssetStays410` | Запрос отозванного до PITR ассета после `e2` | `410 Gone` | Воскрешение удалённого файла |

## Пороги приёмки
- `J8-A ≤ 120 с`; `J8-B ≤ 30 мин`; 0 пропущенных заказов до границы WAL; 0 повторных внешних эффектов; 0 дублей при возобновлении `mig_cursors`.
