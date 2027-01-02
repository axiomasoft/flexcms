# CA-06. Удалить код без ссылок

**Приоритет:** P1. **Зависимости:** до удаления подтвердить отсутствие внешних потребителей. **Владельцы:** пакеты из таблицы.

## Доказательство

По графу классов отобраны файлы, на которые нет ссылок из приложения, загрузчика, инструментов, примеров, тестов и рукописной документации. Ссылки внутри самой группы не считаются. Остались **89 файлов, 8 206 строк**, 3,9 % рабочего PHP. [Полный список](CA-06-files.md). После реализации узлов A–L граф построен заново, состав не изменился. Ни одного из этих классов нет в `resources/contracts/php-api.json`.

| Пакет | Строк | Что входит |
|---|---:|---|
| `core/tenancy` | 2 280 | `Membership/Internal/*` (`PairStore`, `StrictTransport`, `RedisAccountMenuCache`), `ClaimAccountSignup`, `ManagementIdentityHydrator` |
| `core/foundation` | 1 675 | [`SurfaceScanner`](../../../core/foundation/src/Foundation/Tooling/SurfaceScanner.php) и его DTO (дублирует назначение сканера из Packman devtools), `ErrorSourceScanner`, `PsrLogOperationObserver` |
| `core/outbox` | 1 330 | `DirtySet` на Redis, `NatsJetStreamTriggerSeam`, `OutboxConsumerNames` |
| `core/runtime` | 1 290 | [`QueueBoundaryFactory`](../../../core/runtime/src/Tenancy/QueueBoundaryFactory.php), `TenantBindingAdapter`, `CellHttpTenantAdmission`, `CellAdmissionExchange`, `AppRegistry` |
| `core/intl` | 531 | `Territory/Internal/Address`, `Territory/Internal/Reference` |
| Остальные 11 пакетов | 1 100 | компоненты `admin-kit` без экранов, [`ContentSchemaManifest`](../../../packages/content/src/Schema/ContentSchemaManifest.php), `PostgresFieldMatches`, `WebhookCircuitBreaker`, `StudioPoints` и другие |

**Пробное удаление всех 89 файлов** в одноразовой копии ревизии `01589534` (PHPStan и PostgreSQL по разу). На текущей ревизии его нужно повторить:

| Проверка | Результат |
|---|---|
| PHPStan, уровень 8 | 0 ошибок в проекте |
| Unit / Arch | 650 / 80 тестов, успешно |
| Полный `run-qa.sh pg` | 441 тест, 3 ошибки: одна в измерительном пробном тесте аудита, две в `FullInstallerTest` |

`FullInstallerTest` остановился на `Offline dist repository SHA-256 drift`. Это закреплённый отпечаток `config/platform/repository.sha256`, его нужно обновить вместе с удалением. Вторая ошибка вызвана средой: контейнер QA работал от root, а php-fpm от root не запускается (`fpm_unavailable`). От пользователя 1000 сценарий CMS проходит. Проверяйте удаление именно так. Установка CMS **после удаления** не подтверждена.

Не входят: `WebhookMessagePublisher`, его судьбу решает [CA-09](CA-09-webhook-producer.md), и два класса `core/testing`, базовые для внешних тестов.

## Минимальное изменение

Удалять по одному пакету на коммит, от `foundation` к `tenancy`. Для каждого:

1. `tools/bin/ctx impact <Класс>` и поиск строкового имени, псевдонима контейнера, ключа конфигурации.
2. Проверить внешние продукты на этих пакетах. Атрибут `#[Api]` или `#[Spi]` означает цикл устаревания вместо немедленного удаления.
3. Удалить файлы, лишние зависимости `composer.json`, обновить карточки и отпечатки в `config/platform`.

| Вариант | Решение |
|---|---|
| Оставить про запас | Нет: поиск находит эти классы, и они выглядят как готовая реализация. История Git их сохраняет |
| Подключить | Только если владелец назовёт потребителя и срок |
| Удалить | **Да** |

**Эффект:** −8 206 строк. Время запроса не изменится: классы не загружались.

**Риски.** Граф статический. Внешний продукт, строковое имя из базы и рефлексия в него не попадают.

## Приёмка на каждый пакет

- `scripts/run-qa.sh qa`, `scripts/run-qa.sh pg`, `vendor-verify`, `exec php tools/qa/package-reference.php --check`.
- Сборка трёх редакций по [release-checklist](../../../docs/release-checklist.md).
- `flex:modules:compile` и `route:cache` завершаются с кодом 0.

**Миграция:** удаление таблиц сюда не входит. **Откат:** revert коммита пакета.
