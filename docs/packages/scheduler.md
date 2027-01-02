# Однократные отложенные задачи (Scheduler)

[Все пакеты](README.md) · [`core/scheduler`](../../core/scheduler)

Хранит запросы на запуск работы для арендатора и выбирает готовые задания. Контракты планирования и типы запросов находятся в [Foundation](foundation.md), обработчик предоставляет модуль.

## Пример

Передайте [WakeupScheduler](../../core/foundation/src/Scheduling/Contracts/WakeupScheduler.php) заранее подготовленный [WakeupRequest](../../core/foundation/src/Scheduling/Data/WakeupRequest.php) с временем UTC.

```php
$result = $scheduler->schedule($request);
```

## Типичная ошибка и защита

Новый `requestKey` при повторе меняет идентичность задания. Сохраняйте пару `kind` и `requestKey` для того же запроса, сверяйте версию обработчика и область перед применением эффекта.

## Стоимость

Интервал обхода и значение `--limit` команды `flex:scheduler:sweep` влияют на отставание очереди и пиковое число одновременно выбранных запросов. Измеряйте задержку относительно `fireAt`.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/scheduler`](../../core/scheduler/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Scheduler\SchedulerServiceProvider`](../../core/scheduler/src/SchedulerServiceProvider.php) |
| Модуль Packman | [`Flex\Scheduler\SchedulerModule`](../../core/scheduler/src/SchedulerModule.php) |
| Префикс модуля | `sch` |
| Фасеты | `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | [forms](forms.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-scheduler.php`](../../core/scheduler/config/flex-scheduler.php) |
| Artisan | [`flex:scheduler:sweep`](../../core/scheduler/src/Internal/Commands/SweepWakeups.php) |

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_140010_create_sys_wakeup_requests.php`](../../core/scheduler/database/migrations/tenant/2026_10_01_140010_create_sys_wakeup_requests.php) | `sys_wakeup_requests` |
| [`tenant/2026_10_01_140020_add_due_time_index.php`](../../core/scheduler/database/migrations/tenant/2026_10_01_140020_add_due_time_index.php) | — |

<details>
<summary>Связанные тесты (4)</summary>

- [`tests/Feature/Core/AmbientContextIsolationTest.php`](../../tests/Feature/Core/AmbientContextIsolationTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)

</details>

<!-- package-reference:end -->
