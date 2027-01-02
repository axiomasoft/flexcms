# CA-05. Получать последние ревизии страниц одним запросом

**Приоритет:** P1. **Зависимости:** нет, независимо от CA-04. **Владелец:** `packages/content`.

## Доказательство

Решение «последняя ревизия каждой страницы сайта» повторено в пяти местах как `pageKeys()` плюс `latestRevisionNumber()` в цикле. `latestRevisionNumber` делает два запроса: узел и ревизия.

- [`ListPagesOperation::execute`](../../../packages/content/src/Operations/ListPagesOperation.php), MCP `cms.page.list`
- [`PageWorkspace`](../../../packages/content/src/PageWorkspace.php), ещё и `readDraft` на страницу
- [`PublicationPage`](../../../packages/publication/src/Filament/PublicationPage.php)
- [`InspectReleaseImpactOperation`](../../../packages/publication/src/Operations/InspectReleaseImpactOperation.php)
- [`ScheduledReleaseHandler`](../../../packages/publication/src/Scheduling/ScheduledReleaseHandler.php)

Измерено для `ListPagesOperation`: 1 / 10 / 100 страниц дают **3 / 21 / 201** SQL и 2,3 / 12,5 / 99,3 мс (один прогон). Формула 2N + 1, при пределе 500 это 1 001 запрос. Для остальных четырёх вывод сделан чтением кода.

## Минимальное изменение

Добавить в [`DocumentRepository`](../../../packages/content/src/Contracts/DocumentRepository.php) `latestPageRevisions(ExecutionContext $scope): array`, который возвращает `node → locale → int` и `0` для страницы без ревизий. Реализовать в `DocumentRows` рядом с `pageKeys`. Перевести пять вызовов. Три цикла в publication, которые собирают одинаковый массив, заменить целиком.

Сервис или репозиторий в core не нужен: таблицы принадлежат Content, независимых потребителей вне CMS нет.

**Эффект (оценка):** −15…0 строк. `cms.page.list`: 2N + 1 → 1 запрос. В `PageWorkspace` остаётся чтение черновика на страницу, здесь его не трогаем.

**Риски.** `pageKeys` включает страницы только с черновиком. Их нельзя потерять. Порядок `handle, locale` входит в видимый результат.

## Приёмка

- Пустой сайт, только черновик, несколько локалей, tombstone, чужой site: прежний результат.
- `cms.page.list`: одинаковое число SQL при 1, 10 и 100 страницах.
- Права `PageWorkspace` проверяются по каждой странице до отдачи данных.
- `scripts/run-qa.sh pg tests/Feature/Content tests/Feature/Publication tests/Feature/OperationParityTest.php`

**Миграция:** нет. **Откат:** revert.
