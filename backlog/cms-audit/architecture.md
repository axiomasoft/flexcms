# Архитектура: владельцы, вызовы, изменения

[Обзор](README.md) · [Повторное использование](reuse.md) · [Правила агентов](agent-rules.md)

**Вывод.** Слои и направление зависимостей менять не нужно. Один путь проверки публикации, один писатель документов и пакетные чтения уже сделаны, см. [done.md](done.md). Остаётся подключить один движок вебхуков, запустить фоновую работу и удалить код, которого не достигает ни одна сборка. Новых пакетов не предлагается.

Статусы в таблицах: **сделано** — реализовано и покрыто тестом, **открыто** — предложение, которое исполнитель проверяет заново.

## Зависимости

```text
app / studio ──► packages (cms) ──► core: platform ──► core: foundation
   │                                     ▲
   └── app/Composition соединяет два необязательных модуля
```

Направление проверяют [`PackageDependencyArchTest`](../../tests/Arch/PackageDependencyArchTest.php) и [`InternalEncapsulationArchTest`](../../tests/Arch/InternalEncapsulationArchTest.php). Циклов Composer нет, есть один цикл импортов `runtime ↔ testing`.

## Владельцы сейчас и после

| Механизм | Владелец и вход | Решение |
|---|---|---|
| Обнаружение модулей | Foundation: [`ModuleCompiler`](../../core/foundation/src/Modules/Compiler/ModuleCompiler.php), [`PackmanModuleStateStore`](../../core/foundation/src/Modules/Lifecycle/PackmanModuleStateStore.php) | Без изменений. Реестр компилируется до запуска |
| Состав приложения | [`Compositions`](../../app/Composition/Compositions.php) | Без изменений, единственное место необязательных мостов |
| Приложение и сайт | Runtime, Site: [`TrustHostsMiddleware`](../../packages/site/src/Http/TrustHostsMiddleware.php), [`ResolveSite`](../../packages/site/src/Http/ResolveSite.php) | Без изменений. Один SQL, неизвестный хост получает 421 |
| Контекст | Foundation: [`ContextStateHolder`](../../core/foundation/src/Context/ContextStateHolder.php), [`ExecutionContextRunner`](../../core/foundation/src/Context/ExecutionContextRunner.php) | Без изменений. Запасной контекст шины сократить, [CA-10](tasks/CA-10-operation-policy-owner.md) |
| Права | Access: [`AccessChecker`](../../core/access/src/Contracts/AccessChecker.php). Предметные шлюзы в Content и Publication | Без изменений. Шлюзы похожи, но различают ошибки и проверку записей |
| Операции | Класс с `handle()`, [`Input`](../../core/foundation/src/Invocation/Attributes/Input.php). Исполнение: [`OperationBus`](../../core/operations/src/OperationBus.php) → транспорт → [`IdempotentOperationInvoker`](../../core/operations/src/Idempotency/Internal/IdempotentOperationInvoker.php) → обработчик | **Сделано:** договор из сигнатуры, порядок ключей, типизированный договор в Tools ([done.md](done.md)). Открыто: один список запретов для ИИ, [CA-10](tasks/CA-10-operation-policy-owner.md) |
| Черновики | Content: [`SaveDraft`](../../packages/content/src/SaveDraft.php) | **Сделано:** один писатель. Импорт готовой ревизии — [`ImportRevision`](../../packages/content/src/ImportRevision.php) |
| Документы | Content: [`DocumentRepository`](../../packages/content/src/Contracts/DocumentRepository.php) | **Сделано:** `readMany`, `readReferences`, `latestPageRevisions`. Выпуск хранит одно имя документа |
| Публикация | Publication: [`PrepareRelease`](../../packages/publication/src/PrepareRelease.php), [`PublishRelease`](../../packages/publication/src/PublishRelease.php) | **Сделано:** одна проверка, настройки сайта применяются через [`ReleaseDefaults`](../../packages/publication/src/Internal/ReleaseDefaults.php) (CA-22). Открыто: [CA-19](tasks/CA-19-scheduled-publication.md), [CA-20](tasks/CA-20-release-fixed-cost.md) |
| Публичный HTML | [`ReadPublishedPage`](../../packages/publication/src/Queries/ReadPublishedPage.php), [`ResolvePage`](../../packages/publication/src/Queries/ResolvePage.php), [`RenderPage`](../../packages/render/src/RenderPage.php) | Без изменений. 2 SQL на попадание и 304, 5 на промах |
| Медиа | DAM хранит файл, Media — размещение на сайте | Без изменений |
| Импорт | Bundle переносит граф сайта, Import/Export — строки | Без изменений, разные гарантии |
| События | Outbox: [`ClassicOutboxDriver`](../../core/outbox/src/Classic/ClassicOutboxDriver.php). Foundation: [`EventOutbox`](../../core/foundation/src/Messaging/EventOutbox.php), [`StoredEvent`](../../core/foundation/src/Messaging/StoredEvent.php), обработка | **Сделано:** типизированные события |
| Вебхуки | Webhooks: подписки и доставка | **Сделано:** отказ получателя повторяется. Открыто: источник и второй путь в Forms, [CA-09](tasks/CA-09-webhook-producer.md) |
| Фоновая работа | Владелец таблицы | **Сделано (CA-11):** `flex:scheduler:sweep` и `flex:media:sweep` в расписании владельцев с `WriteBarrier`, матрица команд в [`release-checklist.md`](../../docs/release-checklist.md) |
| Восстановление | System: [`WriteBarrier`](../../core/system/src/Release/WriteBarrier.php), [`ReconcileRecovery`](../../core/system/src/Recovery/ReconcileRecovery.php) | Сохранить. Отсутствие ссылок из приложения не доказывает ненужность |
| Распределённые ячейки | Wire, Runtime, Outbox, Kernel | Принято [ADR-013](../../docs/decisions/ADR-013-local-runtime-topologies.md) (вариант C): удаление по `CA-25`…`CA-31` |

## Сквозные пути

### Публикация

```text
PrepareRelease ─ readMany ─ readMany (только новые) ─ readReferences ─ кандидат
PublishRelease ─ tx ─ lockHead ─ decideMany ─ readMany ─ CompareImpact ─ readReferences
               ─ пакетный INSERT ─ CAS head ─ outbox ─ commit
```

Под блокировкой остаются проверка хешей, повторная проверка прав и ссылок, отложенные ограничения, CAS и событие в той же транзакции. Их не сокращать. Тестов с отдельной реализацией проверки больше нет.

### Форма и вебхук

```text
Сейчас
SubmitFormOperation ─ tx: заявка + outbox ─► DeliverFormSubmissionConsumer
    ├ NotificationCenter::notify
    └ подпись → свой DNS → HTTP → отказ = исключение → повтор outbox
WebhookFanout ◄── источника нет

После CA-09
outbox ─► потребитель webhooks ─► WebhookFanout ─► журнал доставок ─► flex:webhooks:deliver
Forms хранит только уведомления
```

### Страница для гостя

```text
Host ─► ResolveSite (1 SQL) ─► head (1 SQL) ─► PageCache ─► RenderPage ─► Blade, ETag
```

Путь работает без сессии и JavaScript. Указатель выпуска всегда читается из базы, поэтому потерянное событие прогрева не показывает старую страницу. Этот запрос не удалять. Основная цена находится раньше, в загрузке приложения: [замер CA-12](../../docs/performance/results/guest-boot.md).

### Операция

```text
HTTP / CLI / MCP ─► OperationInvoker ─► OperationBus (ИИ, маршрут, срок, транзакция)
   ─► LocalBusTransport ─► идемпотентность ─► активность модуля, область клиента, право, поля
   ─► handle() с типами ─► сценарий владельца: транзакция и повторная проверка права
```

Две проверки права не дублируют друг друга. Первая отклоняет вызов дёшево, вторая закрывает отзыв права во время ожидания блокировки.

## Фоновая работа

Захват с арендой реализован в outbox, webhooks, notifications, scheduler, workflow, DAM, custom-fields, search и bulk. Общая форма: блокировка строки (в большинстве `FOR UPDATE SKIP LOCKED`), токен, срок. Решения различаются:

| Механизм | Что решает сам |
|---|---|
| Outbox | порядок по `ordering_key`, квитанции потребителей |
| Webhooks | горизонт повторов, внешний эффект с неизвестным исходом |
| Workflow | сохраняет токен эффекта при повторном захвате |
| DAM | порядок «файл, затем операция», вытеснение старого профиля |
| Scheduler | отмена, поколение, подпись области |

Общий движок потребовал бы параметров для каждого отличия и сделал бы порядок блокировок неявным. **Оставляем локально.** Общий уже есть и достаточен: [`EqualJitterBackoff`](../../core/kernel/src/Retry/EqualJitterBackoff.php), `WakeupScheduler`, outbox. Новая очередь допустима, если ни один из них не подходит.

## Рассмотренные обобщения

| Идея | Потребители | Решение |
|---|---|---|
| Пакетное чтение документов | 5 для последних ревизий, 2 для выпуска | **Сделано** у Content |
| Преобразование outbox в `MessageEnvelope` | 2 после CA-09 | **Делать** в Foundation |
| Одна канонизация JSON | 101 файл с тремя основными кодировщиками | Нет: разные байты, ограничения и ошибки. Выбор дан в [reuse.md](reuse.md) |
| Общий репозиторий с арендой | 9 | Нет, см. выше |
| Один вход черновиков | `handle` и прежний `saveDocument` | **Сделано.** Прежний вывод аудита «оставить два» опровергнут реализацией: импорт и SEO проходят через один путь. Цена: неизвестные поля SEO не сохраняются |
| Базовый авторизатор | 2 | Нет: экономия около 20 строк, связь между ошибками пакетов |
| Разделить `PublishRelease` и `SiteBundleImporter` | — | Не ради размера |

## Как подключаются необязательные функции

1. Модуль в составе редакции объявляет `WithOperations`, `WithEvents`, `WithBlocks`, `WithPanelContributions`. Выключенный модуль не регистрирует обработчики.
2. Потребитель, которому достаточно порта, получает реализацию через провайдер владельца. Пример: [`ReleaseHeadReaderAdapter`](../../packages/publication/src/Adapters/ReleaseHeadReaderAdapter.php).
3. Два необязательных модуля связывает провайдер в `app/Composition`. Пример: [`PublishedSearchServiceProvider`](../../app/Composition/Search/PublishedSearchServiceProvider.php).

Ограничение: 17 пакетов core, включая Webhooks и Search, не объявляют `ModuleDefinition`. Для них `WithEvents` не работает, пока модуль не объявлен.

`?Type $x = null` используется только для функции, которой действительно может не быть. Цена ошибки видна дважды: отсутствие репозитория включало другой алгоритм проверки, а непривязанный `EventOutbox` терял события выпуска. См. [CA-17](tasks/CA-17-container.md).

## Изменение публичных контрактов

Что уже изменилось и как перейти: [done.md](done.md#совместимость-и-откат). Ещё предлагается:

| Контракт | Изменение | Задача |
|---|---|---|
| `OperationBus`, `OperationBusInvokerAdapter` | − `aiPolicyCheck`, `contextResolver` обязателен | CA-10 |
| `OperationHandler` | Только для динамических обработчиков | CA-15 |
| `DocumentManager::create`, `SubmitFormOperation::handle` и другие | Выполнено: объект предметной области вместо длинного списка (CA-16, см. [done.md](done.md)) | [done.md](done.md) |
| `ContentManager` | Выполнено: удалён, `PageDraftTransfer` переведён на `DocumentRepository` и `SaveDraft` (CA-16) | [done.md](done.md) |
