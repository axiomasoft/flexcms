# Что уже сделано и чем доказано

[Обзор](README.md) · [Синтаксис для разработчика](developer-api.md) · [Архитектура](architecture.md)

Всё ниже реализовано в ветке `claude/relaxed-pascal-vjocst` поверх `01589534`. Независимого ревью ещё не было, его нужно провести до слияния. Команды проверок и результат на последней ревизии собраны в [README](README.md#проверки).

| Узел | Коммит | Рабочий код | Что доказал |
|---|---|---:|---|
| A. Операция с типизированным `handle()` | `fef1f44a` | +493 −1233 | Входной договор можно вывести из сигнатуры |
| B. Сервисы собирает контейнер | `fef1f44a` | вместе с A | Ручные фабрики не нужны, где они повторяют конструктор |
| C. Одна проверка публикации (CA-03) | `23badc17` | +262 −593 | Гонки проверяют путь приложения |
| D. Пакетные чтения выпуска (CA-04) | `23badc17` | вместе с C | Рост SQL исчезает без кеша и ослабления проверок |
| E. Один путь записи документа | `801e446e` | +262 −990 | Импорт и SEO не требуют своих запросов к таблицам |
| F. Вебхук формы, порядок ключей, списки, права (CA-01, 02, 05) | `d5f27aa2` | +172 −122 | Дефекты воспроизведены и закрыты |
| G. Типизированные события | `95afc1d0` | +344 −428 | Событие публикуется одним вызовом |
| H. Выпуск наследует настройки сайта | `f75bd3e1` | +160 −143 | Расписание и агент больше не сбрасывают сайт |
| I. Типизированные блоки | `e01eb224` | +425 −254 | Описание блока не повторяет поле трижды |
| K. Маршруты с параметрами, мёртвый запрос | `e957c6a5`, `8884e9cd` | +5 −100 | Сверка маршрутов работает для настоящих адресов |
| L. Одно имя документа в выпуске (CA-18) | `cf43e776` | +73 −2 | Один документ не попадает в выпуск дважды |
| M. Явный запуск фоновых команд (CA-11) | PR #58 | +33 | `flex:scheduler:sweep` и `flex:media:sweep` зарегистрированы у владельцев в `Schedule` с настраиваемым `sweep_cron`, `withoutOverlapping()` и `WriteBarrier`; остальные команды задокументированы в `docs/release-checklist.md` |
| N. Настройки сайта в выпуске (CA-22) | PR #59 | — | Смена домена и языков применяется со следующим неизменяемым выпуском: старый домен уходит в `domainAliases` (301 при активной привязке, 421 при отключённой), откат проверяет активную корневую привязку и восстанавливает `locale`, удаление языка с опубликованными страницами возвращает 422 со списком, не-корневой `path_prefix` отклоняется (422), approval фиксирует домен и языки, баннер в панели предупреждает о невыпущенных изменениях |
| O. Ошибки поиска и виджета не скрываются (CA-21) | PR #60 | +39 −23 | `PublishedPageSearchProjector` читает ревизии одним пакетом `readMany()` без `catch (Throwable)`, оставляя прежний индекс при сбое; `SiteOverviewWidget` отдаёт ошибки БД в `SafeWidgetBoundary` вместо нуля страниц |
| P. Источник вебхуков (CA-09, шаги 1 и 2) | PR #61 | +466 −238 | Шаг 1: `core/webhooks` подключён к outbox через `WebhookOutboxConsumer` и `WebhooksModule` (`whk`), общий разбор вынесен в `MessageEnvelopeMapper::fromOutboxEvent()`/`eventVersion()`, необъявленные темы и устаревшая эпоха пропускаются до `Inbox::claim()`, `WebhookMessagePublisher` удалён, добавлен `HostNamedWorkPrincipal`. Шаг 2: легаси-доставка вебхуков удалена из `DeliverFormSubmissionConsumer` (`packages/forms` `+37 −116`), добавлен канонический `FormSubmissionWebhookProjector` (без PII), `AssembledWebhookOutboxTest` проверяет полный путь через `core/webhooks` |
| Q. Замер загрузки гостевого запроса (CA-12) | PR #62 | 0 | 55 прогонов (5 серий × 40 запросов): E0 без регрессии; H1 **делать** (`route:cache`: boot p50 −33,7%, TTFB −25,3%, разрешения 6 113 → 524); H2 **делать в upstream Chatom** (после `route:cache` `chat` всё ещё добавляет +13,57 мс / +95% к boot и +632 файла); H3 **закрыть сейчас** (boot −22,0%, TTFB −10,7%, жёсткая связность `FilamentSource`). [Отчёт](../../docs/performance/results/guest-boot.md) |
| R. Типизированные инструменты и обработчики (CA-15) | PR #63 | `src` +285 −153 | `TypedOperationHandler` перенесён в `Invocation/Laravel` (`#[Spi]`) с фильтрацией входов по схеме, защитой `int`/`float` от `bool`/нечисловых строк, поддержкой `1.0` для int-enum и привязкой контекста/принципала по имени параметра; `ApiToolValidator` (совместимость схемы и возврат `array`) и `GuardedToolInvoker` принимают типизированный `handle()` (порядок проверок ИИ прежний); `OperationHandler` помечен `#[Internal]` (оставлен для динамических/эхо-обработчиков `Bulk*`, `MetadataOperation`, `StubOperationHandler`, `StubToolHandler`, `MutatingHandler`); `WebhookOperation` (все 9 `contractHash` без изменений) и 6 обработчиков `Operations/Testing` переведены на типизированный `handle()`. |
| S. Один владелец запретов ИИ и обязательный `contextResolver` (CA-10) | PR #64 | `src` +6 −48 | `OperationBus::AI_FORBIDDEN_ACTIONS` стал публичным единственным источником для `AiAgentPolicyGuard::FORBIDDEN_CATEGORIES`; удалён параметр `$aiPolicyCheck` из `OperationBus::__construct()`; `$contextResolver` стал обязательным в `OperationBusInvokerAdapter::__construct()` (дублирующий запасной `ExecutionContext` удалён; запасной контекст в `OperationBusRegistrar` оставлен до отдельной проверки `platform-core`). |
| T. Простые вызовы для разработчика (CA-16) | PR #65 | +362 −344 | `NewDocument`/`DocumentVariantUpdate`, `FormEntry`, `NewForm`, `SettingsScope`, `EffectiveValues`, `ChangeSet::$baseReleaseNo`, удалён `ContentManager` |
| U. Замеры пределов публикации и блокировок (CA-13) | PR #66 | 0 | PG 17.12: Q1 `lockHead` raw p95 ≤ 230,4 мс (retry W=4 N=1000: 1364,9 мс); Q2 152,1 КиБ/выпуск (54–542 МиБ/год при 1–10/день); Q3 S=500 **509 SQL / p95 182,9 мс → создана CA-24**. [Отчёт](../../docs/performance/results/publication-limits.md) |
| V. Пакетная блокировка разделов (CA-24) | PR #67 | +16 −3 | `SaveDraft::lockTarget` блокирует все разделы одним `SELECT … FOR UPDATE ORDER BY handle`: при S=500 SQL **509 → 9**, медленный редактор SQL p95 **182,85 → 15,37 мс** (−91,6 %), всего p95 **210,71 → 23,62 мс** (−88,8 %) |
| W. Пакетные чтения `AuditSeoOperation`, `ResolvePage::layout` и PHPDoc `ContentAuthorizer` (CA-23, часть) | PR #68 | +29 −17 | Одинаковое число SQL при 1/12 страницах в SEO-аудите и 1/8 общих разделах на холодном `ResolvePage` |
| X. Удалены дубль `Outbox\Consumer\EqualJitterBackoff` и неиспользуемый `Kernel\Support\Uuid` (CA-14, часть) | PR #69 | +3 −115 | Потребители переведены на `Kernel\Retry\EqualJitterBackoff`, `positiveInt` оставлен до `CA-06` |
| Y. Упрощение регистраций контейнера в CMS-пакетах (CA-17, часть) | PR #70 | +10 −22 | Убраны лишние замыкания в `content`, `media`, `seo`, `render`, `publication`; `alias` сохраняет `scoped`; `IssuePreview` не тронут; паритет графа зависимостей проверен `EditionCompositionBindingsTest` |
| Z. Упрощение регистраций контейнера в `core/dam`, `core/notifications`, `core/scheduler` (CA-17, часть) | PR #71 | +16 −64 | Убраны лишние замыкания `DatabaseManager::connection()` и forwarding-алиасы; `ConversionCoordinator` оставлен (принимает `Connection`); паритет зависимостей проверен `EditionCompositionBindingsTest` |
| AA. Сигнал недостижимых классов в `architecture.php` (CA-07, пункты 2–3) | PR #72 | 0 в `src` | Выделен общий `tools/qa/architecture/ReachabilityGraph.php`; срез `d7d90c9e`: regular 248 / 23 865, `apiSpi` 75 / 2 796, `testing` 13 / 1 038; снятие исключения `implements` ждёт `CA-06` |
| AB. Постоянная цена выпуска (CA-20) | PR #73 | +42 −17 | Prepare: 26 → 20 SQL (медиана 9.79 → 8.71 мс, p95 24.82 → 11.86 мс, 5 прогонов); пакетный `INSERT` в `cms_references`; publish оставлен 78 SQL (медиана 27.43 → 27.46 мс, p95 40.44 → 32.38 мс) после ревью GPT-6.3 Astra: кросс-транзакционный кеш `pg_control_system()` убран (риск PgBouncer/обрыва соединения), проверка права `cms.publication` перед `insertRelease` и полная перепроверка затронутых страниц после media/snapshot в `PrepareRelease` сохранены |
| AC. Публикация по расписанию (CA-19) | PR #74 | +655 −26 | Контракт `WakeupReader` + `ScheduledWakeup` без нарушения владения таблицами, авто-`DataScope` и `listScheduled()` в `ScheduledReleasePlanner`, операция `cms.release.schedule` (запрет ИИ включая `AgentPrincipalIdentity`, строгая проверка дат/DST, UTC в БД), UI и отмена на `PublicationPage` (`ScheduledReleaseFlowTest` 7/7, `AssembledOperationParityTest` + `AdminPanelPluginArchitectureTest` 9/9); запуск `flex:scheduler:sweep` в `schedule:run` приходит из PR #58 (`CA-11`) |
| AD. Удаление кода без ссылок (CA-06) | PR #75 | +0 −8 206 | Удалены все 89 недостижимых файлов (0 ссылок в репозитории, 0 в `php-api.json`, 0 совпадений во внешних репозиториях `axiomasoft/{flexstore,flexcms-bitrix-migrate,flexcms-search-meilisearch,flexcrm}`); обновлены `config/platform/*`, `editions/*/composer.lock` и карточки пакетов |
| AE. Решение о распределённой топологии (CA-08) | PR #76 | 0 | Принят [ADR-013](../../docs/decisions/ADR-013-local-runtime-topologies.md) (вариант C по итогам консультации с GPT-6.3 Astra): ядро поддерживает только `classic` и `modular-box`; работа разбита на задачи `CA-25`…`CA-31` |
| AF. Удаление альтернативного SQL outbox (CA-25) | PR #77 | +17 −450 | Удалены `Outbox`, `OutboxRelay`, `SqlOutbox`, `SqlOutboxRelay`, `LeasedMessage`, `OutboxLeaseLost`, `OutboxRefused` (плюс записи в `CoreErrorCode`, `PackageProblemDefinitions`, `error-codes.json`, `php-api.json`, `MessagingRegistrar`, `MessagingFixtures`); `DistributedBrokerPublisherConsumer` переименован в `BrokerPublisherConsumer` с прежним `CONSUMER_NAME` (`flexcms/foundation:broker_publisher`) и проверкой `restoreEpoch` против `_context`, `restoreEpoch` и `_messaging.scope`; добавлен тест устаревшей эпохи в `AssembledOutboxDeliveryTest` |
| AG. Утилиты без потребителя в `core/kernel` (CA-31) | PR #78 | +0 −2 239 | Удалены `Money/{MoneyAmount,ZeroFloatAssertion}`, `StateMachine/{InvalidTransitionException,StateMachine,TransitionGraph}`, `Database/Sql/PgTableReferenceScanner`, маппинг `InvalidTransitionException` в `ProblemExceptionHandler` и профильные тесты; сохранены `StateMachineSqlGuard` и `brick/math` (нужен `JcsCanonicalizer`); обновлены `docs/packages/kernel.md` и `docs/architecture/metrics.md` |
| AH. CLI восстановления и релиза (CA-26) | PR #79 | +1068 −23 | Добавлены тонкие команды `flex:recovery:verify`, `flex:recovery:reconcile` (всегда `trafficAllowed=false`) и `flex:release:reconcile` поверх `VerifyRestoredSet`, `ReconcileRecovery` и `ReconcileRelease` + общий строгий загрузчик `OperatorJsonInput`; сквозной тест `RecoveryAndReleaseCliTest` |
| AI. Локальные Operations/Kernel и удаление `config/topology.php` (CA-27) | PR #80 | +133 −1 452 | Удалены `RuntimeTopology::Distributed` (`FLEX_TOPOLOGY=distributed` отвергается fail-closed), `WireBusTransport`, `CompiledTopologyRouteResolver`, `OperationRouteResolver`, `TopologyRoute`, `config/topology.php`, `TopologyCompiler`, `CompiledTopology`, `TopologySection`, `CompileTopologyCommand`; `OperationBus` и `MessagingRegistrar` переведены на локальный режим (`ClassicOutboxDriver`); сохранены `BoxControlPlane`, `LocalBusTransport`, `BusInTransactionGuard`, `OperationBusRegistrar` и все локальные проверки прав/дедлайнов/идемпотентности |
| AJ. Удаление cell runtime/testing и Wire-проекции (CA-28) | PR #81 | +256 −2 049 | Удалены `core/runtime/src/Wire/*`, `CellRuntimeBindings`, `TopologyOptions`, `RedisSignedEntitlementGate`, `EntitlementCacheState`, `ReadyController`, `TenantQueueRegistrar`, `CellProcessScope`, `CellTenantBinding*`, `CellTenantRuntimeFactory`, `ScopeBindingValidator`, `TenantSelectionMode`, `ServiceComponentTestCase`, `WireReceiver`; `RuntimePoisonedException` вынесен в `core/runtime`; Wire-проекция и `flexcms/wire` убраны из `core/runtime` |
| AK. Удаление партиционированного `core/outbox` (CA-29) | `ca-29-remove-partitioned-outbox` | — | Удалены `Consumer/`, `DirtySet/`, `Intent/`, `Schema/`, `Transport/`, `OutboxWriter`, `PartitionedPgOutboxDriver`, `AfterCommitDirtySetPublisher`, `RemoteCustody*`, `PartitionedOutboxAndIntentPg17Test`; `Classic/` полностью сохранён и отвязан от `OutboxSchemaConfig`, `ErrorRedactor` очищен от `WireError`, `flexcms/wire` убран из `core/outbox/composer.json` |

Рост в узле I дают два новых класса, 251 строка. Сами описания, компилятор и генератор стали короче на 108 строк.

## Найденные и закрытые дефекты

| Дефект | Последствие | Тест |
|---|---|---|
| Вебхук формы считал 503 доставкой | Заявка терялась без повтора | `FormIdempotencyAndRetentionTest` |
| Одна неработающая форма задерживала все свои заявки | Очередь вставала | там же |
| Хеш запроса зависел от порядка ключей | Ложный 409 на повторе | `JsonCanonicalAndIdempotencyTest` |
| Гонки публикации проверяли код, которого нет в приложении | Ложная уверенность | `PublicationRaceTest` |
| Публикация по расписанию требовала сборку `b1` | Задание всегда падало | `AssembledPublishReleaseTest` |
| Снятие по расписанию только не упоминало страницу | Страница оставалась на сайте | там же |
| Выпуск от агента сбрасывал тему и языки | Сайт терял оформление и переводы | там же |
| Первый выпуск без домена публиковал ссылки на `site.test` | Неверный канонический адрес | там же |
| Ограничения `minimum`, `maximum` и списки значений операций не проверялись | Договор расходился с поведением | `TypedOperationTest` |
| Модуль не мог объявить маршрут с параметром | Forms объявлял несуществующий адрес | `ConflictDetectorTest` |
| Меню или раздел, названные по UUID, попадали в выпуск второй раз, а страницу нельзя было снять | Два меню на сайте, непонятный отказ | `AssembledPublishReleaseTest` |
| Повреждённое событие считалось обработанным | Тихая потеря | `StoredEventTest` |

Через публикацию по расписанию прошло сразу три ошибки, потому что прежний тест подменял подготовку выпуска заглушкой. Новый тест проходит весь путь до HTTP-ответа.

## Измерения публикации

Одна страница на сайте из N страниц. PostgreSQL 17, PHP 8.5.14, одна локаль, **один прогон**. Число SQL повторяемо, миллисекунды показывают только порядок.

| N | До: подготовка / выпуск, SQL | После, SQL | До, мс | После, мс |
|---:|---:|---:|---:|---:|
| 2 | 25 / 76 | 26 / 77 | 24 / 61 | 28 / 90 |
| 11 | 52 / 103 | 26 / 77 | 60 / 91 | 34 / 72 |
| 101 | 322 / 373 | 28 / 79 | 327 / 289 | 61 / 124 |
| 301 | 922 / 973 | 36 / 87 | 871 / 655 | 139 / 188 |
| 199 страниц сразу | 1909 / 3148 | 1222 / 2263 | 1597 / 2426 | 1518 / 2663 |

На маленьком сайте выигрыша нет. При выпуске 199 страниц время выпуска не уменьшилось. После этих замеров узел F дополнительно сократил цену одного изменённого документа с 6 и 11 запросов до 2 и 2. Повторного замера времени не было.

`cms.page.list`: было 2N + 1 запросов, стал один.

## Совместимость и откат

| Изменение | Что сделать при обновлении |
|---|---|
| Операции, события, блоки | Перекомпилировать модули и блоки (`CompiledModules::SCHEMA_VERSION` повышен с 6 до 7; старый `flex-modules.php` отвергается, несовместимые дескрипторы подписчиков без `payload` вызывают `UnexpectedValueException`) |
| Порядок ключей в хеше и `CanonicalRegistryFingerprint` | `CanonicalRegistryFingerprint` включает все объявления операций реестра, поэтому изменение любой одной операции меняет `contractHash` у всех операций; повтор старых запросов до окончания срока хранения ключей идемпотентности (и старые курсоры с числовыми ключами) может дать 409 |
| `handle(RequestContext, array)` у своих операций | Перевести на типизированную сигнатуру |
| `FormSubmissionReceived` удалён, конструкторы `PublicationReleased` и `SubmissionReceived` изменены | Слушать `SubmissionReceived` (обязательные аргументы: `submissionId`, `formId`, `formHandle`, `submittedAt`; опциональные: `actorKind`, `actorId`, `restoreEpoch`). Строки outbox и имена подписчиков прежние |
| `ChangeSet` без `reservedSubtrees`, тема и сборка необязательны | Убрать аргумент |
| `ContainsGrant`, `PublishedGrantKey` удалены | Потребителей в репозитории не было |
| `DocumentRepository` изменён | Добавлены `handles()`, обновлены сигнатуры `latestPageRevisions()`, `readMany()`, `readReferences()`, удалён `pageKeys()` — обновить внешние реализации интерфейса |
| `AccessDecider` и `ExposeMcp` | Добавлен обязательный метод `AccessDecider::decideMany()`; изменён порядок позиционных аргументов `ExposeMcp` |
| `SavePageSeo` и `ImportRevision` не сохраняют неизвестные поля верхнего уровня envelope | Проверить, пишет ли их внешний продукт |
| `SiteBundleImporter` | Проверка блоков при импорте отложена (как документировано в `ImportRevision`); `assets.registryChecksum` исходной установки не переносится; начальный выпуск теперь публикует `PublicationReleased` в `sys_outbox_events` при наличии `EventOutbox` |
| Вложенные ссылки меню | Проверяются при сохранении (`SaveDraft`) и публикации (`CandidateGraphValidator`), переносятся в `IdRemapper`; индексация дочерних ссылок в `cms_references` оставлена за рамками PR, так как требует миграции существующего индекса |
| Задания расписания, сохранённые до обновления | Содержат `agency` и `b1`. Отменить и запланировать заново |
| `DocumentManager::create` / `updateVariant` (CA-16) | Передавать `NewDocument` / `DocumentVariantUpdate` вместо списка позиционных параметров |
| `SubmitFormOperation::handle` / `FormManager::submit` (CA-16) | Передавать `FormEntry` (проверку `$beforePersist` оставлять отдельным аргументом) |
| `FormsRepository::createForm` / `FormManager::createForm` (CA-16) | Передавать `NewForm` |
| `CascadeSettingsStore::put` / `JsonSchemaSettingsForm::resetOverride` (CA-16) | Передавать `SettingsScope::global()`, `::tenant(...)` или `::site(...)` |
| `SaveDraft::handle`, `SealRevision::handle`, `ValidateDocument::handle` (CA-16) | Передавать `EffectiveValues` (по умолчанию пустой) вместо трёх массивов |
| `ChangeSet` (CA-16) | Использовать `baseReleaseNo` вместо `baseGeneration`; чтение старых кандидатов из кеша по `baseGeneration` сохранено |
| `ContentManager` (CA-16) | Удалён; вызывать `DocumentRepository`, `SaveDraft`, `SealRevision`, `CreatePage`, `CreateMenu` и `PageWorkspace` напрямую |

Схема базы не менялась. Откат — revert коммитов от последнего к первому, повторная компиляция модулей/блоков и восстановление предыдущих реестров. Обычный revert не вернёт уже отброшенные при импорте или SEO-записи неизвестные верхнеуровневые поля.
