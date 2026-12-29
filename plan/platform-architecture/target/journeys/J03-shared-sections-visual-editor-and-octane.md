# J03 · Общие секции, Visual Editor и изоляция Octane

- **Контракты:** [K03](../specs/contracts/K03-execution-context-tenancy-and-octane.md), [K07](../specs/contracts/K07-content-blueprints-publication-and-render.md), [K08](../specs/contracts/K08-admin-filament5-ux-and-safety.md)
- **Эталон:** [execution-context.json](../golden-vectors/execution-context.json) · **Фазы:** [P07](../phases/P07.md), [P09](../phases/P09.md)

## Пошаговый сценарий

1. Секция `weekly` задаёт `limit = 6`. Страница A (`/delivery`) переопределяет локально на `4`; страница B (`/promo`) наследует `6`.
2. Обновить `weekly` до `8` и выпустить новый `Release`: на странице A остаётся `4`, на странице B становится `8`.
3. В 2-контурном Visual Editor на странице A проверить лестницу слоёв (`Код → Секция 8 → Локально 4`) и нажать **«Сбросить переопределение»** (`operation = reset`, не `null`). После публикации на A и B оба показывают `8`.
4. Открыть страницу A в двух вкладках: сохранить вкладку 1 (`lock_version 1 → 2`), затем сохранить вкладку 2 с `lock_version = 1`.
5. Прогнать **500 последовательных запросов** в одном долгоживущем процессе Octane, чередуя сайты `s1`/`s2`/`s3`, включая аварийное исключение на `s2`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `NoIslandAroundInspector` | Поиск `@island` в шаблонах инспектора | 0 совпадений | Гонка last-response-wins |
| `OptimisticLockPreserveForm` | Конфликт `lock_version` на вкладке 2 | `$this->halt(true)` в `beforeSave()`, введённый текст сохранён | Тихая перезапись или сброс формы |
| `OctaneContextLeak` | Исключение в запросе `s2`, затем запрос `s1` | `s1` видит только свой `ExecutionContext` и кэш | Утечка контекста между запросами |
| `StaleQueueEpoch` | Job очереди с `restoreEpoch = e1` при активном `e2` | Отклонён (`stale_epoch_job`) | Выполнение устаревшего задания |
| `HistoricalRefLeak` | Impact-запрос для `release_no = 2` | Ссылка, бывшая только в `r1`, отсутствует | Протечка старых ссылок |

## Пороги приёмки
- Точная прогрессия `4/6 → 4/8 → 8/8`; 0 утечек RAM/контекста за 500 запросов Octane; 0 ложных записей при drag-and-drop.
