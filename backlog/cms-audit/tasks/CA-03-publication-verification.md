# CA-03. Оставить один путь проверки публикации

**Приоритет:** P1. **Зависимости:** нет. **Блокирует:** [CA-04](CA-04-publication-batch.md). **Владелец:** `packages/publication`.

## Доказательство

[`PublishRelease::reverifyDocumentsAndImpact`](../../../packages/publication/src/PublishRelease.php) выбирает одну из двух проверок:

| Путь | Когда | Кто использует |
|---|---|---|
| `DocumentRepository` + `CompareImpact::handle` | обе зависимости есть | приложение: [`ContentServiceProvider`](../../../packages/content/src/ContentServiceProvider.php) всегда привязывает репозиторий, `PublicationServiceProvider` передаёт оба |
| `verifyReferenceIndexFromJson` + `CompareImpact::analyzeRelease` | репозиторий `null` | только тесты |

`makePublisher()` в [`PublicationTestCase`](../../../tests/Feature/Publication/PublicationTestCase.php) не передаёт `documentRows`. От этого класса наследуют 11 наборов, включая [`PublicationRaceTest`](../../../tests/Feature/PublicationRaceTest.php). Значит, обязательная проверка гонок исполняет путь, которого нет в приложении: другие запросы и длительность блокировки, нет `assertDocumentsAllowed` внутри транзакции. Рабочий путь покрывает [`AssembledPublishReleaseTest`](../../../tests/Feature/Publication/AssembledPublishReleaseTest.php), но не весь набор гонок.

## Минимальное изменение

1. Перевести `PublicationTestCase` на настоящий `DocumentRows` и `CompareImpact::handle`. Упавшие сценарии разобрать как новые сведения о рабочем пути.
2. Сделать `documentRows` и `compareImpact` обязательными в `PublishRelease`.
3. Удалить `verifyReferenceIndexFromJson` и `analyzeRelease`.

Остальные необязательные зависимости `PublishRelease` этой задачей не менять. Часть из них отражает допустимый состав редакции.

**Эффект (оценка):** −200…−220 строк `src`, −1 публичный метод. SQL рабочего пути тот же. Тесты заметно меняются: это главная цена.

**Потребители:** все наборы на `PublicationTestCase`, `ImpactNoHistoricalLeakTest` напрямую вызывает `analyzeRelease`. Внешний код с ручной сборкой `PublishRelease` получит ошибку конструктора вместо ослабленного пути.

**Риски.** Вместе с методом можно потерять проверку утечки истории. Сначала перенесите её утверждения на `handle`, затем удаляйте.

## Приёмка

- `grep -rn "analyzeRelease\|verifyReferenceIndexFromJson" packages core app tests` пуст.
- `PublicationRaceTest` проходит на `DocumentRows`. Отзыв права на документ во время ожидания блокировки отменяет выпуск без событий и записей.
- Намеренная порча `cms_references` в копии делает набор красным.
- `scripts/run-qa.sh pg tests/Feature/PublicationRaceTest.php tests/Feature/Core/AssembledOutboxDeliveryTest.php tests/Feature/Publication tests/Unit/Publication`

**Миграция и откат:** данных не касается, откат обычным revert.
