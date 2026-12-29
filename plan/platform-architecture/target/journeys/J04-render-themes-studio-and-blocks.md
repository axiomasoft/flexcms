# J04 · 4-слойный каскад `Render`, `studio/` и блоки

- **Контракты:** [K07](../specs/contracts/K07-content-blueprints-publication-and-render.md)
- **Эталон:** [module-manifest.json](../golden-vectors/module-manifest.json) · **Фазы:** [P06](../phases/P06.md), [P12](../phases/P12.md)

## Пошаговый сценарий

1. Скомпилировать реестр блоков из `packages/blocks` и `examples/studio-pickup-demo` в `bootstrap/cache/flex-blocks.php`.
2. Выполнить параметризованную матрицу из **15 комбинаций** слоёв `studio/{site} → theme → parentTheme → package` и вариантов `default`/`compact`.
3. Подложить в `studio/s1/blocks/.../override.json` локальный `default` при наличии пакетного `compact` — запросить `compact`.
4. Отрендерить статью и страницу с 24 карточками на сервере холодным и тёплым кэшем.
5. Собрать релиз с устаревшим `baseDigest` в `override.json` и проверить остановку до переключения трафика.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `ExactVariantWins` | Локальный `default` + пакетный `compact` | Выбран пакетный `compact` | Локальный `default` перехватил выбор |
| `ThemeCycleRejected` | `themeA → themeB → themeA` | Ошибка компиляции | Бесконечный цикл тем |
| `MissingSlotRejected` | Удалён обязательный слот в override | Отказ сборки релиза | Тихий fallback на чужой слой |
| `ZeroJsZeroScan` | Повторный рендер статьи и 24 карточек | 0 байт JS витрины/панели, `catalogScans = 0` | Обращение к FS или лишний JS |
| `OldReleaseAssetsAlive` | Запрос ассета прошлого релиза после переключения | Прежние байты по старому digest | Перезапись старого URL |

## Пороги приёмки
- 15/15 кейсов матрицы зелёные; 0 JS и 0 `catalogScans` на контентных страницах; Node.js на runtime-сервере отсутствует.
