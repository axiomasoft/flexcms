# Что использовать для типовой задачи

[Обзор](README.md) · [Архитектура](architecture.md) · [Правила агентов](agent-rules.md)

Все API в таблицах **существуют** в этой ветке. Предлагаемые методы собраны [отдельно](#предлагаемые-api), примеры вызовов — в [developer-api.md](developer-api.md). Перед использованием проверьте символ через `tools/bin/ctx locate <Имя>`: он чувствителен к регистру и ищет имена, а не смысл.

## Запись и операции

| Задача | Использовать | Живой пример | Предел |
|---|---|---|---|
| Операция CLI, REST или MCP | Класс с типизированным `handle()` и атрибуты из [`core/sdk/src/Attributes`](../../core/sdk/src/Attributes), список в `operations()` модуля | [`GetPageOperation`](../../packages/content/src/Operations/GetPageOperation.php), запись: [`CreatePageDraftOperation`](../../packages/content/src/Operations/CreatePageDraftOperation.php) | REST и MCP включаются явно |
| Проверить право | [`AccessChecker`](../../core/access/src/Contracts/AccessChecker.php), внутри CMS шлюз пакета | [`Forms\Inbox`](../../packages/forms/src/Inbox.php) | После ожидания блокировки проверить снова |
| Повтор команды | `idempotency:` в `#[Operation]`, хранит [`IdempotencyStore`](../../core/operations/src/Idempotency/Contracts/IdempotencyStore.php) | `CreatePageDraftOperation` | Черновик хранит свой `operation_key` вместе с версией |
| Страницы с курсором | [`CursorCodec`](../../core/operations/src/Pagination/Contracts/CursorCodec.php), [`CursorPageBuilder`](../../core/operations/src/Pagination/Laravel/CursorPageBuilder.php) | [`WebhookManagement::deliveries`](../../core/webhooks/src/Internal/WebhookManagement.php) | Порядок обязан заканчиваться уникальным полем |
| Массовая работа | `core/operations/src/Bulk` | [`BulkSubmitGateway`](../../core/operations/src/Bulk/Laravel/BulkSubmitGateway.php) | Не для нескольких строк одной транзакции |
| Сохранить страницу | [`SaveDraft::handle`](../../packages/content/src/SaveDraft.php) | [`SavePageDraftOperation`](../../packages/content/src/Operations/SavePageDraftOperation.php) | Единственный писатель черновика. SEO: [`SavePageSeo`](../../packages/content/src/SavePageSeo.php), импорт: [`ImportRevision`](../../packages/content/src/ImportRevision.php) |
| Читать документы из другого пакета | [`DocumentRepository`](../../packages/content/src/Contracts/DocumentRepository.php) | `PrepareRelease` | В цикле не вызывать: `readMany`, `readReferences`, `latestPageRevisions` |
| Проверить право на много документов | `AccessDecider::decideMany` | `PublishRelease` | — |
| Опубликовать изменение | [`PublicationManager`](../../packages/publication/src/PublicationManager.php) и `ChangeSet` | [`ScheduledReleaseHandler`](../../packages/publication/src/Scheduling/ScheduledReleaseHandler.php) | Тему, сборку и языки не передавать, если они не меняются. Снять страницу: `withdrawals` |

## События и фон

| Задача | Использовать | Живой пример | Предел |
|---|---|---|---|
| Событие вместе с записью | [`EventOutbox::publish`](../../core/foundation/src/Messaging/EventOutbox.php) и класс с `#[StoredEvent]`, в той же транзакции | [`SubmitFormOperation`](../../packages/forms/src/Operations/SubmitFormOperation.php) | `orderingKey` блокирует следующие события этого ключа |
| Реакция модуля на событие | `WithEvents`, класс с `handle(ExecutionContext, Событие)` | [`WarmPublishedPage`](../../packages/publication/src/Events/WarmPublishedPage.php) | Минимум одна доставка. Отказ сообщать исключением |
| Реакция из состава приложения | `EventConsumerRegistry::register` через `afterResolving` | [`MessagingRegistrar`](../../core/foundation/src/Messaging/Laravel/MessagingRegistrar.php) | `module` в descriptor должен быть активен |
| Выполнить позже | [`WakeupScheduler`](../../core/foundation/src/Scheduling/Contracts/WakeupScheduler.php) | [`ScheduledReleasePlanner`](../../packages/publication/src/Scheduling/ScheduledReleasePlanner.php) | Нужен `flex:scheduler:sweep`, [CA-11](tasks/CA-11-background-schedule.md) |
| Уведомить сотрудника | [`NotificationCenter`](../../core/notifications/src/Inbox/Contracts/NotificationCenter.php) | `DeliverFormSubmissionConsumer::deliverNotifications` | Устойчивый `requestKey` обязателен |
| Отправить вебхук | `core/webhooks` | **Готового пути от события нет**, [CA-09](tasks/CA-09-webhook-producer.md) | Не копировать `deliverWebhook` из Forms |
| Пауза между повторами | [`Kernel\Retry\EqualJitterBackoff`](../../core/kernel/src/Retry/EqualJitterBackoff.php) | [`ClassicOutboxDriver`](../../core/outbox/src/Classic/ClassicOutboxDriver.php) | Одноимённый класс в Outbox — обёртка |
| Своя очередь с арендой | Сначала outbox или Wakeup. Иначе таблица у владельца | [`WorkflowIntentStore`](../../core/workflow/src/Execution/Internal/WorkflowIntentStore.php) | Объяснить отличие состояний |

## Контекст, настройки, данные

| Задача | Использовать | Живой пример | Предел |
|---|---|---|---|
| Текущая область CMS | [`ContextStateHolder::require`](../../core/foundation/src/Context/ContextStateHolder.php) | `ListPagesOperation` | Не создавать `ExecutionContext` с данными по умолчанию |
| Работа в области | [`ExecutionContextRunner`](../../core/foundation/src/Context/ExecutionContextRunner.php), для `DataScope` [`WorkScopeRunner`](../../core/foundation/src/Context/Contracts/WorkScopeRunner.php) | [`OutboxEventProcessor`](../../core/foundation/src/Messaging/OutboxEventProcessor.php) | Сохранять app и restore epoch |
| Контекст для пакета platform | `TenantContextResolver::current` | [`SweepWakeups`](../../core/scheduler/src/Internal/Commands/SweepWakeups.php) | Не собирать `TenantContext` вручную |
| Параметр установки | `ConfigSection` и readonly options | [`FormsConfigSection`](../../packages/forms/src/Config/FormsConfigSection.php) | `env()` только в `config` |
| Настройка из панели | [`CascadeSettingsStore`](../../core/foundation/src/Settings/CascadeSettingsStore.php) | `packages/seo/src/Settings` | Уровни и секретность задаёт схема |
| Таблица | `SchemaSetProvider`, `OwnsSchema` | [`FormsModule`](../../packages/forms/src/FormsModule.php) | Пишет только владелец |
| Импорт строк или сайта | [`TransferSink`](../../core/import-export/src/Contracts/TransferSink.php) или `packages/bundle` | [`SiteBundleImporter`](../../packages/bundle/src/SiteBundle/SiteBundleImporter.php) | Выбирать по гарантии, не по формату |

### Соответствие контекста

`CursorCodec` и пакеты platform принимают счёт и рабочую область. Для CMS: `accountId` = `ExecutionContext::$tenantId`, `workspaceId` = `$context->scope->scopeId` (ID сайта), `operationId` = ID операции. `filters` содержит каждый фильтр запроса, иначе курсор можно применить к другой выборке. Рабочего потребителя `CursorCodec` в `packages/` пока нет, ближайший находится в Webhooks.

## Страница, панель, медиа

| Задача | Использовать | Живой пример | Предел |
|---|---|---|---|
| Блок | `php artisan flex:make:block`, [`Block`](../../packages/render/src/Blocks/Block.php) и [`Field`](../../packages/render/src/Blocks/Field.php) | `packages/forms/blocks/Contact` | Без таблиц и SQL |
| Тип материала, экран, модуль | `flex:make:blueprint`, `flex:make:admin-page`, `flex:make:module` | [Руководство по контенту](../../docs/development/content.md) | Проверить созданные права |
| Поле в чужом редакторе | [`SlotContribution`](../../core/panels/src/Data/SlotContribution.php), [`FormSlotCoordinator`](../../core/admin-kit/src/Foundation/FormSlotCoordinator.php) | [`SeoMetaTabSlot`](../../packages/seo/src/Admin/SeoMetaTabSlot.php) | Сохранение через операцию владельца |
| Один выпуск или его автор | [`ReleaseRepository`](../../packages/publication/src/Contracts/ReleaseRepository.php) | `IndexPublishedPagesConsumer` | `listReleases()` читает всю историю сайта. Для одного поля добавить узкий метод |
| Картинка на странице | [`MediaPickerField`](../../core/admin-kit/src/Components/MediaPickerField.php), [`PreparePagePlacements`](../../packages/media/src/Publication/PreparePagePlacements.php) | `PrepareRelease` | Файл подтверждает публикация |
| Данные опубликованной страницы | [`PublishedPageSearchProjector`](../../packages/publication/src/Search/PublishedPageSearchProjector.php) | [`PublishedPageSearch`](../../app/Composition/Search/PublishedPageSearch.php) | Только активный выпуск |
| Кеш страницы | [`PageCache`](../../packages/publication/src/Contracts/PageCache.php) | `ResolvePage` | Без личных данных |

## Мелкие функции

| Задача | Использовать | Предел |
|---|---|---|
| Строгое поле строки SQL | [`TypedValue`](../../core/kernel/src/Support/TypedValue.php), 66 файлов | Не для внешнего ввода |
| UUID | `Str::isUuid`, [`Kernel\Identifiers\UuidV7`](../../core/kernel/src/Identifiers/UuidV7.php) | `Kernel\Support\Uuid` предлагается удалить |
| Новый подписываемый JSON | [`JcsCanonicalizer`](../../core/kernel/src/Json/JcsCanonicalizer.php), `JcsDigest` | RFC 8785 |
| Хеш запроса операции | [`JsonCanonical`](../../core/operations/src/Validation/Laravel/JsonCanonical.php) | Не зависит от порядка ключей |
| Проверка подписанного манифеста | [`CanonicalJson`](../../core/trust/src/Verify/CanonicalJson.php) | Дробные числа запрещены |
| Запись файла целиком | [`AtomicFile`](../../core/kernel/src/Support/AtomicFile.php) | — |
| Ограниченный кеш процесса | [`BoundedCache`](../../core/kernel/src/Support/BoundedCache.php) | Сбросить в Octane |

Сохранённый хеш нельзя перевести на другой кодировщик без сравнения байтов и срока хранения.

## Предлагаемые API

**Их ещё нет.** До выполнения задачи новый код использует текущие методы или сначала выполняет задачу.

| API | Заменит | Задача |
|---|---|---|
| Преобразование `ClassicOutboxEvent` → `MessageEnvelope` | разбор внутри одного потребителя | [CA-09](tasks/CA-09-webhook-producer.md) |
| `positiveInt` для разборщиков настроек | восемь закрытых методов | [CA-14](tasks/CA-14-small-consolidation.md) |
