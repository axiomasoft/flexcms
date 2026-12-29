# J01 · Stage-1 установка, оффлайн-лицензия и независимость `editions/*`

- **Контракты:** [K01](../specs/contracts/K01-monorepo-editions-and-arch-guards.md), [K10](../specs/contracts/K10-stage1-trust-recovery-and-migrate.md)
- **Эталон:** [recovery-and-sitebundle.json](../golden-vectors/recovery-and-sitebundle.json) · **Фазы:** [P04](../phases/P04.md), [P12](../phases/P12.md)

## Пошаговый сценарий

1. Запустить собранный автономный `flex-setup.php` (`bootstrapper/`) на чистом PHP 8.5 + `ext-sodium` в директории без `vendor/` и Laravel.
2. Подать подписанный Ed25519 конверт релиза `editions/cms` и тестовой активации; прервать процесс до и после записи `stp_steps`, затем повторить.
3. Убедиться, что создана ровно 1 строка `sys_installations` (`stage = 'ready'`), 1 `StaffUser`, 1 `Site` и 1 канонический `site_bindings`.
4. Повторить сценарий для `editions/store`: убедиться, что повтор установки НЕ удваивает остаток товара и НЕ создаёт вторую строку `sys_installations`.
5. Проверить автоудаление `flex-setup.php` по TTL 30 мин и запуск `php artisan flex:doctor`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `CmsNoStore` | Инвентаризация `editions/cms` | 0 классов `Commerz\*`/`FlexStore\*`, 0 таблиц `cmz_*`/`str_*`, 0 `core/tenancy` | Присутствует торговый пакет в CMS |
| `BadSignature` | Изменённый 1 байт в `payloadB64` | Отказ до записи в БД | Принят поддельный конверт |
| `SequenceRollback` | Квитанция `sequence = 6` после `floor = 7` | `SequenceGuard::REGRESSION` | Откат пола последовательности |
| `OfflineRuntime` | HTTP-запрос с блокировкой исходящей сети | `200 OK`, 0 исходящих запросов лицензии | Runtime-звонок к издателю |
| `LeftoverSetup` | `flex-setup.php` оставлен в `public/` | `flex:doctor` → `FAILURE` | Пропущена проверка TTL |

## Пороги приёмки
- По 2 чистые установки на `cms` и `store`; 0 несанкционированных `vendor/` импортов в `bootstrapper/` и `packages/trust/src/Verify/`.
