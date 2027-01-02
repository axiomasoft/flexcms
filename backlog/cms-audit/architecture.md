# Архитектура: владельцы, вызовы, изменения

[Обзор](README.md) · [Повторное использование](reuse.md) · [Правила агентов](agent-rules.md)

**Вывод.** Слои и направление зависимостей менять не нужно. Наименьшая согласованная архитектура — текущая, но с одним рабочим путём проверки публикации, пакетным чтением у владельца данных, одним подключённым движком вебхуков и без кода, которого не достигает ни одна сборка. Новых пакетов и новых базовых абстракций не предлагается.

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
| Операции | Operations: [`OperationBus`](../../core/operations/src/OperationBus.php) → транспорт → [`IdempotentOperationInvoker`](../../core/operations/src/Idempotency/Internal/IdempotentOperationInvoker.php) → обработчик | Один список запретов для ИИ. Порядок ключей [CA-02](tasks/CA-02-json-canonical-order.md) |
| Черновики | Content: [`SaveDraft`](../../packages/content/src/SaveDraft.php) | Оставить два входа, см. ниже |
| Документы | Content: [`DocumentRepository`](../../packages/content/src/Contracts/DocumentRepository.php) | Три пакетных метода, [CA-04](tasks/CA-04-publication-batch.md), [CA-05](tasks/CA-05-latest-revisions.md) |
| Публикация | Publication: [`PrepareRelease`](../../packages/publication/src/PrepareRelease.php), [`PublishRelease`](../../packages/publication/src/PublishRelease.php) | Убрать проверку только для тестов, [CA-03](tasks/CA-03-publication-verification.md) |
| Публичный HTML | [`ReadPublishedPage`](../../packages/publication/src/Queries/ReadPublishedPage.php), [`ResolvePage`](../../packages/publication/src/Queries/ResolvePage.php), [`RenderPage`](../../packages/render/src/RenderPage.php) | Без изменений. 2 SQL на попадание и 304, 5 на промах |
| Медиа | DAM хранит файл, Media — размещение на сайте | Без изменений |
| Импорт | Bundle переносит граф сайта, Import/Export — строки | Без изменений, разные гарантии |
| События | Outbox: [`ClassicOutboxDriver`](../../core/outbox/src/Classic/ClassicOutboxDriver.php). Foundation: реестр и обработка | Без изменений для классического режима |
| Вебхуки | Webhooks: подписки и доставка | Подключить источник, убрать второй путь из Forms, [CA-01](tasks/CA-01-forms-webhook-ack.md), [CA-09](tasks/CA-09-webhook-producer.md) |
| Фоновая работа | Владелец таблицы | Сделать запуск явным, [CA-11](tasks/CA-11-background-schedule.md) |
| Восстановление | System: [`WriteBarrier`](../../core/system/src/Release/WriteBarrier.php), [`ReconcileRecovery`](../../core/system/src/Recovery/ReconcileRecovery.php) | Сохранить. Отсутствие ссылок из приложения не доказывает ненужность |
| Распределённые ячейки | Wire, Runtime, Outbox, Kernel | Решение владельца, [CA-08](tasks/CA-08-distributed-topology.md) |

## Сквозные пути

### Публикация

```text
Сейчас
PrepareRelease ─ read × N (до) ─ read × N (после) ─ readReferences × N ─ кандидат
PublishRelease ─ tx ─ lockHead ─ права ┬ приложение: read × N ─ CompareImpact::handle ─ refs × N
                                       └ тесты: SQL × N ─ CompareImpact::analyzeRelease
               ─ INSERT pub_routes × N ─ CAS head ─ outbox ─ commit

После CA-03 и CA-04
PrepareRelease ─ readMany (до) ─ readMany (только новые) ─ readReferencesMany ─ кандидат
PublishRelease ─ tx ─ lockHead ─ права ─ readMany ─ CompareImpact::handle ─ readReferencesMany
               ─ пакетный INSERT ─ CAS head ─ outbox ─ commit
```

Исчезают `verifyReferenceIndexFromJson`, `analyzeRelease` и вторая `loadRevisions`. Остаются проверка хешей, повторная проверка прав и ссылок под блокировкой, отложенные ограничения, CAS и событие в той же транзакции.

### Форма и вебхук

```text
Сейчас
SubmitFormOperation ─ tx: заявка + outbox ─► DeliverFormSubmissionConsumer
    ├ NotificationCenter::notify
    └ подпись → свой DNS → HTTP → результат отброшен → квитанция
WebhookFanout ◄── источника нет

После CA-01                               После CA-09, шаг 2
HTTP-отказ → исключение → повтор outbox    outbox ─► потребитель webhooks ─► WebhookFanout
                                                  ─► журнал доставок ─► flex:webhooks:deliver
                                           Forms хранит только уведомления
```

### Страница для гостя

```text
Host ─► ResolveSite (1 SQL) ─► head (1 SQL) ─► PageCache ─► RenderPage ─► Blade, ETag
```

Путь работает без сессии и JavaScript. Указатель выпуска всегда читается из базы, поэтому потерянное событие прогрева не показывает старую страницу. Этот запрос не удалять. Основная цена находится раньше, в загрузке приложения: [CA-12](tasks/CA-12-measure-guest-boot.md).

### Операция

```text
HTTP / CLI / MCP ─► OperationInvoker ─► OperationBus (ИИ, маршрут, срок, транзакция)
   ─► LocalBusTransport ─► идемпотентность ─► активность модуля, область клиента, право, поля
   ─► OperationHandler ─► сценарий владельца: транзакция и повторная проверка права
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
| Пакетное чтение документов | 5 для последних ревизий, 2 для выпуска | **Делать** у Content |
| Преобразование outbox в `MessageEnvelope` | 2 после CA-09 | **Делать** в Foundation |
| Одна канонизация JSON | 101 файл с тремя основными кодировщиками | Нет: разные байты, ограничения и ошибки. Выбор дан в [reuse.md](reuse.md) |
| Общий репозиторий с арендой | 9 | Нет, см. выше |
| Один вход черновиков | `handle` и `saveDocument` | Нет. Первый проверяет блоки по схеме, второй сохраняет неизвестные поля импорта и SEO. Права, CAS и повтор есть в обоих |
| Базовый авторизатор | 2 | Нет: экономия около 20 строк, связь между ошибками пакетов |
| Разделить `PublishRelease` и `SiteBundleImporter` | — | Не ради размера. Сначала CA-03 уменьшит зависимости |

## Как подключаются необязательные функции

1. Модуль в составе редакции объявляет `WithOperations`, `WithEvents`, `WithBlocks`, `WithPanelContributions`. Выключенный модуль не регистрирует обработчики.
2. Потребитель, которому достаточно порта, получает реализацию через провайдер владельца. Пример: [`ReleaseHeadReaderAdapter`](../../packages/publication/src/Adapters/ReleaseHeadReaderAdapter.php).
3. Два необязательных модуля связывает провайдер в `app/Composition`. Пример: [`PublishedSearchServiceProvider`](../../app/Composition/Search/PublishedSearchServiceProvider.php).

Ограничение: 17 пакетов core, включая Webhooks и Search, не объявляют `ModuleDefinition`. Для них `WithEvents` не работает, пока модуль не объявлен.

`?Type $x = null` используется только для функции, которой действительно может не быть. В конструкторах таких зависимостей 259. Случай CA-03 показывает цену: отсутствие обязательной зависимости молча включило другой алгоритм.

## Изменение публичных контрактов

| Контракт | Изменение | Задача |
|---|---|---|
| `DocumentRepository` | + `readMany`, + `readReferencesMany`, + `latestPageRevisions` | CA-04, CA-05 |
| `CompareImpact` | − `analyzeRelease` | CA-03 |
| `PublishRelease` | две зависимости становятся обязательными | CA-03 |
| `OperationBus`, `OperationBusInvokerAdapter` | − `aiPolicyCheck`, `contextResolver` обязателен | CA-10 |
| Событие `forms.submission.received` | без порядка между заявками | CA-01 |

Это предложения. В текущем коде новых методов нет.
