# Словарь FlexCMS

В задаче, коде и ревью сначала назовите предмет и владельца. Фраза «обновить версию страницы» неоднозначна. Для редактора это может быть сохранение черновика с `expectedVersion`, для публикации — включение конкретной `revision` в новый `releaseNo`. У этих действий разные исполнители, права и последствия.

Пять базовых понятий платформы — **App, Site, Module, Component и Package**. Остальные термины уточняют контекст. Ссылка в каждой строке ведёт к примеру реализации или контракту владельца. Последняя колонка перечисляет подмены, которых следует избегать в новых именах. Существующие ключи API, SQL и событий сохраняют написание своего контракта.

## Как уточнить задачу

| Двусмысленная формулировка | Что написать в задаче |
|---|---|
| «Выключить плагин» | Назвать владельца и действие. Например, для установленного расширения проверить [DisablePackage](../../core/extensions/src/DisablePackage.php). Для опционального поиска проверить настройки состава редакции. |
| «Проставить tenant по домену» | Указать привязку сайта по host и пути, проверить связь с App и брать аккаунт из проверенной привязки. Не копировать доменное имя в `tenantId`. |
| «Обновить кэш релиза» | Уточнить, нужно ли выпустить новый релиз, прогреть страницы уже активного релиза или перестроить поисковую проекцию. |
| «Дать доступ пользователю» | Назвать тип вызывающей стороны, право, область и конкретную запись. Для агента указать делегировавшего пользователя. |

## Установка и изоляция

| Термин | Владелец и пример | Смысл и частая ошибка |
|---|---|---|
| **App** · приложение | `core/runtime` · [AppDescriptor](../../core/runtime/src/Apps/AppDescriptor.php) | Композиция модулей с `appId`, slug и режимом изоляции. В одном App бывает несколько сайтов. Не подставляйте `siteId` или slug вместо `appId`. |
| **Application** · экземпляр приложения | `core/runtime` · [AppBootstrap::create](../../core/runtime/src/Bootstrap/AppBootstrap.php) | В инфраструктурном коде это объект `Illuminate\\Foundation\\Application`. Переменная `$app` в провайдере обычно обозначает контейнер. Её нельзя использовать как идентификатор App. |
| **Installation** · установка | `core/setup` · [InstallationMarker](../../core/setup/src/InstallationMarker.php), `core/system` · [SystemInstallationStore](../../core/system/src/SystemInstallationStore.php) | Долгоживущий экземпляр системы с `installation_id` в `sys_installations`. Маркер хранит `account_id` и `deployment_id` отдельно. |
| **Deployment** · развёртывание | `core/setup` · [DeploymentOptions](../../core/setup/src/Data/DeploymentOptions.php), `core/kernel` · [RuntimeTopology](../../core/kernel/src/Runtime/RuntimeTopology.php) | Условия запуска, пути к топологии, корням доверия и барьеру записи. Смена редакторского релиза сайта не означает развёртывание кода. |
| **Site** · сайт | `packages/site` · [Site](../../packages/site/src/Models/Site.php), [ResolveSite](../../packages/site/src/Http/ResolveSite.php) | Публичный канал внутри App. У сайта есть локали и привязки host + префикс пути. Домен сам по себе не определяет сайт. Отсутствие подходящей привязки даёт 421. |
| **Tenant** · контур изоляции | `core/foundation` · [ExecutionContext::toSelection](../../core/foundation/src/Context/ExecutionContext.php) | `tenantId` определяет, чьи данные доступны в текущем режиме изоляции. Это не имя схемы БД и не идентификатор пользователя. |
| **Account** · клиентский аккаунт | `core/tenancy` · [AccountRead](../../core/tenancy/src/Account/Contracts/AccountRead.php), `core/foundation` · [AccountRef](../../core/foundation/src/Context/Data/AccountRef.php) | Объект со статусом, возможностями и лимитами. Участник аккаунта и сам аккаунт имеют отдельные идентификаторы. |
| **Organization** · организация | `core/runtime` · [CellTenantRuntimeFactory::withOrgLink](../../core/runtime/src/Tenancy/CellTenantRuntimeFactory.php) | В привязке аккаунта организация обозначается `orgId` с префиксом `org_`. Расширение `flex:org_link` требует версию связи. Нельзя вывести `orgId` из UUID аккаунта или приравнять его к `companyId`. |
| **Workspace** · рабочее пространство | `core/tenancy` · [WorkspaceResolver](../../core/tenancy/src/Workspace/Contracts/WorkspaceResolver.php), `core/foundation` · [WorkspaceRef](../../core/foundation/src/Context/Data/WorkspaceRef.php) | Пространство с типом и местом в иерархии. В маршруте `/w/{slug}` учитывается членство. Видимость одного пространства не распространяется на все сайты аккаунта. |
| **Cell** · ячейка исполнения | `core/runtime` · [CellManifest](../../core/runtime/src/Data/CellManifest.php) | Граница сервиса с проверяемыми схемами БД, очередями и ролью из `service.json`. Идентификатор ячейки обозначает сервис. Для выбора клиента нужна отдельная привязка. |

[ExecutionContextTenantResolver](../../core/foundation/src/Context/ExecutionContextTenantResolver.php) переносит `tenantId` в `AccountRef.id`, а области `site` и `workspace` — в `WorkspaceRef` с сохранением типа. Это правило преобразования для конкретного потребителя. Для проверки реальных лимитов аккаунта нужна модель аккаунта, поскольку адаптер создаёт ссылку с пустыми списками возможностей и лимитов.

## Состав и расширение системы

| Термин | Владелец и пример | Смысл и частая ошибка |
|---|---|---|
| **Module** · модуль | `packages/content` · [ContentModule](../../packages/content/src/ContentModule.php) | Предметная единица Packman с декларацией операций, прав и других функций. `ContentModule` объявляет префикс `cms`. Регистрация провайдера сама по себе не объявляет модуль. |
| **Package** · пакет | Каталог пакета · [packages/content/composer.json](../../packages/content/composer.json) | Единица поставки и зависимостей Composer. Пакет может быть библиотекой без модуля. Имя пакета и имя модуля могут совпадать. |
| **Component** · компонент | `packages/blocks` · [Hero/Definition](../../packages/blocks/blocks/Hero/Definition.php) | Повторно используемая единица интерфейса. Блок `core.hero` задаёт поля и варианты отображения. Компонент не владеет таблицами и не выполняет прямых SQL-записей. |
| **Extension** · расширение | `core/extensions` · [RequestInstall](../../core/extensions/src/RequestInstall.php), `core/foundation` · [ModuleCompositionPolicy](../../core/foundation/src/Modules/ModuleCompositionPolicy.php) | Подключаемая функциональность с жизненным циклом установки или активации. Запись в `ext_requests` выражает намерение. Она не доказывает, что расширение уже активно. |
| **Plugin** · плагин | `core/identity` · [AdminPanelPluginContributor](../../core/identity/src/Contracts/AdminPanelPluginContributor.php) | Реализация контракта конкретной принимающей системы. Здесь это `AzGuard\\Contracts\\Plugins\\Plugin`. Уточняйте систему вместо общего «плагин Flex». |
| **Integration** · интеграция | `core/search` · [SearchIntlServiceProvider](../../core/search/src/Integration/Intl/SearchIntlServiceProvider.php) | Связь между существующими возможностями. При включении интеграции локализованные поля участвуют в поисковой проекции. Отдельный модуль для этой связи не обязателен. |
| **Capability** · возможность | `app` · [Capability](../../app/Composition/Capability.php), `core/operations` · [CapabilityDescriptor](../../core/operations/src/Versioning/Data/CapabilityDescriptor.php) | В составе редакции это опция вроде `Search`. В API это версионированный набор операций и лимитов. Доступность функции не предоставляет пользователю право её вызвать. |
| **Facet** · аспект модуля | `core/foundation` · [WithOperations](../../core/foundation/src/Modules/Contracts/WithOperations.php) | Дополнительный контракт `With*`, по которому система получает объявления от модуля. Например, `operations()` возвращает классы обработчиков. Флаг активации имеет другой смысл. |
| **Provider** · поставщик | `packages/content` · [BlueprintProvider](../../packages/content/src/Contracts/BlueprintProvider.php), `packages/render` · [RenderServiceProvider](../../packages/render/src/RenderServiceProvider.php) | Укажите, что поставляется. Первый отдаёт определения типов, второй регистрирует зависимости Laravel. Нельзя полагаться на создание объектов только из-за суффикса Provider. |
| **Contribution** · вклад модуля | `core/panels` · [PanelContribution](../../core/panels/src/Data/PanelContribution.php), `packages/content` · [ContentPanelContribution](../../packages/content/src/Filament/ContentPanelContribution.php) | Декларация того, что модуль добавляет в чужую точку расширения. Владелец панели определяет, когда и где применить вклад. |
| **Registry** · реестр | `core/panels` · [PanelContributionRegistry](../../core/panels/src/Registries/PanelContributionRegistry.php) | Собирает и применяет объявления по правилам конкретной области. Зарегистрированная поверхность может быть недоступна текущему пользователю. |
| **Descriptor** · описание объекта | `core/foundation` · [ModuleDescriptor](../../core/foundation/src/Modules/Data/ModuleDescriptor.php) | Метаданные одного обнаруженного модуля, включая зависимости и операции. Описание обработчика не заменяет работающий экземпляр. |
| **Manifest** · манифест | Packman · [ModuleManifest](../../extra/vendors/packman/packages/modules/src/Data/Lifecycle/ModuleManifest.php), `packages/publication` · [Manifest](../../packages/publication/src/Data/Manifest.php) | Декларация состава для конкретной задачи. Первый описывает модуль, второй фиксирует ревизии, маршруты и ресурсы релиза. Уточняйте вид манифеста. |

## От модели контента до читателя

| Термин | Владелец и пример | Смысл и частая ошибка |
|---|---|---|
| **Blueprint** · определение типа контента | `packages/content` · [TypeDefinition](../../packages/content/src/Blueprints/TypeDefinition.php) | Версионируемое описание типа, полей, ограничений и представлений в коде. Одна запись коллекции не является Blueprint. |
| **Schema** · схема | `packages/content` · [SchemaSnapshot](../../packages/content/src/Blueprints/Compiler/SchemaSnapshot.php), `core/foundation` · [OperationSchema](../../core/foundation/src/Invocation/Attributes/OperationSchema.php) | Структурный контракт. Уточняйте, о чём речь — поля контента, JSON операции или структура БД. Изменение JSON-схемы не даёт разрешения на DDL в веб-запросе. |
| **Document** · документ | `packages/content` · [DocumentKey](../../packages/content/src/Documents/DocumentKey.php) | Редакционная единица в контексте сайта с `nodeId` и локалью. Для чтения только по `nodeId` не хватает области и языка. |
| **Page** · страница | `packages/content` · [NodeKind::Page](../../packages/content/src/Documents/NodeKind.php), [PageBody](../../packages/content/src/Documents/PageBody.php) | Один из видов документа наряду с секцией, меню и глобальными данными. URL — маршрут чтения, он не заменяет идентификатор страницы. |
| **EditorContext** · текущая область редактора и пользователь | `packages/content` · [EditorContext](../../packages/content/src/Data/EditorContext.php) | Пара ExecutionContext и Principal для одного серверного действия. Разрешается заново из запроса. Для чтения и записи нужны отдельные проверки прав. |
| **Draft** · черновик | `packages/content` · [DraftDocument](../../packages/content/src/Documents/DraftDocument.php), [DraftPatch](../../packages/content/src/Editing/DraftPatch.php) | Редактируемое состояние с версией для проверки конкурентных изменений. `expectedVersion` из открытой вкладки относится к черновику. |
| **DraftReceipt** · квитанция сохранения | `packages/content` · [DraftReceipt](../../packages/content/src/Editing/DraftReceipt.php) | Версия, ключ команды и хеш принятого черновика. Повтор последней команды помечается `replayed`. [Границы повтора](../decisions/README.md#повтор-записи-страницы) |
| **Revision** · ревизия | `packages/content` · [Revision](../../packages/content/src/Documents/Revision.php) | Неизменяемая версия одного документа. `toDraftDocument()` переносит её номер в `baseRevision`. Последняя ревизия может ещё не быть опубликована. |
| **Release** · релиз сайта | `packages/publication` · [ReleaseRef](../../packages/publication/src/Data/ReleaseRef.php) | Нумерованный согласованный набор ревизий и маршрутов сайта. `releaseNo` может отсутствовать до первой публикации. Релиз кода развёртывания имеет отдельную идентичность. |
| **Publication** · публикация | `packages/publication` · [PublishRelease](../../packages/publication/src/PublishRelease.php) | Действие, которое фиксирует релиз и условно меняет указатель сайта в `pub_release_heads`. Для SQL используйте полное имя таблицы. Сокращение `pub_heads` из описаний не является её именем. |
| **Snapshot** · снимок | `packages/content` · [ConfirmedSnapshot](../../packages/content/src/Blueprints/Snapshots/ConfirmedSnapshot.php) | Зафиксированное состояние источника. Для подтверждённого снимка коллекции нужны проверка исходных данных, ревизия и ссылка на релиз. Черновое состояние для этого недостаточно. |
| **Generation** · поколение | `core/search` · [GenerationRef](../../core/search/src/Rebuild/Data/GenerationRef.php), `packages/publication` · [ReleaseRef](../../packages/publication/src/Data/ReleaseRef.php) | Номер конкретной версии производных данных. В `ReleaseRef` свойство `generation` отражает `releaseNo`. Перестройка поискового индекса имеет собственное поколение. |
| **Epoch** · эпоха восстановления | `core/system` · [RotateRestoreEpoch](../../core/system/src/Recovery/RotateRestoreEpoch.php) | `restoreEpoch` отделяет работу до восстановления БД от работы после него. Совпадение номера релиза не позволяет повторно использовать старое состояние другой эпохи. |
| **Cache** · кэш | `packages/publication` · [PageCache](../../packages/publication/src/Contracts/PageCache.php) | Заменяемое хранилище производных данных. Наличие записи в кэше не доказывает, что релиз всё ещё активен или данные доступны зрителю. |
| **Projection** · проекция | `packages/publication` · [PublishedPageSearchProjector](../../packages/publication/src/Search/PublishedPageSearchProjector.php) | Преобразование исходных данных под задачу чтения и его результат. Поиск получает индексируемые страницы активного релиза. Правки вносят в источник. |
| **Read Model** · модель чтения | `packages/publication` · [PageView](../../packages/publication/src/Data/PageView.php) | Форма данных, нужная читателю. В `PageView` входят статус, маршрут, блоки и метаданные. Модель можно собрать без сохранения в кэш. Передавать её вместо патча черновика нельзя. |

## Исполнение и доступ

| Термин | Владелец и пример | Смысл и частая ошибка |
|---|---|---|
| **Scope** · область | `core/foundation` · [ScopeDimension](../../core/foundation/src/Context/ScopeDimension.php) | Тройка `tenantId`, `scopeType`, `scopeId`. Для сайта используйте `new ScopeDimension($tenantId, 'site', $siteId)`. Совпадения двух ID без типа недостаточно. |
| **Context** · контекст | `core/foundation` · [ExecutionContext](../../core/foundation/src/Context/ExecutionContext.php) | Установка, приложение, tenant, область, режим изоляции, локаль, канал и эпоха. `scope.tenantId` должен совпадать с `tenantId`. Данные запроса не задают доверенный контекст. |
| **Identity** · идентичность | `core/identity` · [StaffUser](../../core/identity/src/Models/StaffUser.php), [Customer](../../core/identity/src/Models/Customer.php) | Учётная запись в конкретной системе аутентификации. Одинаковый email не делает покупателя сотрудником панели. |
| **Principal** · вызывающая сторона | `core/foundation` · [контракт Principal](../../core/foundation/src/Context/Contracts/Principal.php), `core/access` · [реализация](../../core/access/src/Principal.php) | Тип и идентификатор стороны, для которой проверяют права. Для ИИ-агента сохраняются и клиент, и делегировавший пользователь. Одного `userId` недостаточно. |
| **Actor** · участник действия | `core/foundation` · [CurrentActor](../../core/foundation/src/Audit/Contracts/CurrentActor.php) | Ответ на вопрос «кто выполнил действие» в аудите. Запись аудита не служит доказательством полномочий следующего вызова. |
| **Subject** · субъект или предмет | `core/identity` · [StaffUser](../../core/identity/src/Models/StaffUser.php), `core/custom-fields` · [FieldValuesChanged::envelope](../../core/custom-fields/src/Values/Events/FieldValuesChanged.php) | В AzGuard субъект получает права. В сообщении `subject` указывает на предмет события, здесь это запись с изменёнными полями. Не используйте его как ID автора. |
| **Permission** · право | `packages/content` · [ContentModule::permissions](../../packages/content/src/ContentModule.php) | Именованное право модуля, например `cms.document.write`. Объявление права не выдаёт его конкретному субъекту. |
| **Ability** · разрешённое действие | `core/access` · [Principal::hasAbility](../../core/access/src/Principal.php) | Ограничение вызывающей стороны, например списка действий API-ключа. Строка может совпадать с permission. Для конкретной записи дополнительно проверяют [AccessChecker](../../core/access/src/Contracts/AccessChecker.php). |
| **Policy** · правило решения | `core/tools` · [AiAgentPolicyGuard](../../core/tools/src/Internal/AiAgentPolicyGuard.php) | Ограничение, действующее при выполнении. Передача права пользователя агенту не отменяет отдельные запреты для агента. |

## Операции и сообщения

| Термин | Владелец и пример | Смысл и частая ошибка |
|---|---|---|
| **Operation** · операция | `core/sdk` · [атрибут Operation](../../core/sdk/src/Attributes/Operation.php), `core/operations` · [описание Operation](../../core/operations/src/Definition/Data/Operation.php) | Версионированный контракт с ID, режимом и политиками. Добавление маршрута само по себе не создаёт операцию. |
| **Command** · команда | `packages/content` · [SavePageDraftOperation](../../packages/content/src/Operations/SavePageDraftOperation.php) | Намерение изменить состояние, например `cms.page.save_draft`. Команда Artisan обозначает один из способов запуска и может выполнять даже запрос чтения. |
| **Query** · запрос | `packages/content` · [GetPageOperation](../../packages/content/src/Operations/GetPageOperation.php) | Чтение без изменения предметного состояния. `cms.page.get` читает черновик или ревизию. SQL-запрос — деталь реализации. |
| **Action** · прикладное действие | `packages/content` · [SaveDraft](../../packages/content/src/SaveDraft.php) | Исполняет законченный сценарий по типизированным входным данным. Действие кнопки или транспортный обработчик может делегировать ему работу. |
| **Handler** · обработчик | `core/foundation` · [OperationHandler](../../core/foundation/src/Invocation/Contracts/OperationHandler.php) | Принимает вызов по определённому контракту. Обычная операция объявляет поля входа параметрами `handle()`, низкоуровневый контракт получает контекст, вход и параметры маршрута раздельно. Обработчик события имеет другой контракт. |
| **Event** · событие | `packages/publication` · [PublicationReleased](../../packages/publication/src/Events/PublicationReleased.php) | Состоявшийся факт. Подписчики на `publication.released.v1` реагируют на публикацию. Просьба опубликовать релиз — команда. |
| **Message** · сообщение | `core/foundation` · [MessageClass](../../core/foundation/src/Messaging/Enums/MessageClass.php) | Передаваемая единица с объявленным назначением. Различаются доменное событие, интеграционное событие и команда. Подписка на локальное событие сама по себе не создаёт внешний контракт. |
| **Envelope** · конверт | `core/foundation` · [MessageEnvelope](../../core/foundation/src/Messaging/Data/MessageEnvelope.php), `core/kernel` · [EventEnvelope](../../core/kernel/src/Events/EventEnvelope.php) | Обёртка полезной нагрузки с метаданными доставки. В `MessageEnvelope` версия формата и версия контракта полезной нагрузки независимы. Учитывайте тип ожидаемого конверта. |
| **Outbox** · исходящий журнал | `core/foundation` · [EventOutbox::publish](../../core/foundation/src/Messaging/EventOutbox.php), `core/outbox` · [EventPublisherInterface](../../core/outbox/src/Contracts/EventPublisherInterface.php) | Запись о будущей доставке фиксируется в транзакции предметного изменения. Вызов сети после commit без сохранённой записи не даёт этой гарантии. |
| **Inbox** · учёт входящей доставки | `core/foundation` · [Inbox::claim](../../core/foundation/src/Messaging/Contracts/Inbox.php) | Квитанция подписчика фиксируется в транзакции его эффекта. При `false` повторный эффект пропускают. Пользовательский список уведомлений с тем же названием решает другую задачу. |

## Сокращения в коде и ревью

| Сокращение | Расшифровка и применение |
|---|---|
| CMS / UI | Content Management System — система управления контентом. User Interface — пользовательский интерфейс. |
| DTO / VO | Data Transfer Object — данные для передачи. Value Object — значение с собственными правилами корректности и сравнения. |
| API / SPI / SDK | Application Programming Interface — интерфейс вызова. Service Provider Interface — точка взаимодействия с поставщиком. Software Development Kit — набор инструментов и контрактов разработки. |
| CLI / MCP | Command-Line Interface — интерфейс командной строки. Model Context Protocol — протокол доступа к явно открытым инструментам. |
| REST / JSON | Representational State Transfer — архитектурный стиль взаимодействия. JavaScript Object Notation — формат данных. |
| CAS | Compare-and-swap — условная запись при совпадении ожидаемой версии или указателя. |
| DDL / RLS | Data Definition Language — команды изменения структуры БД. Row-Level Security — ограничение доступа на уровне строк. |
| SSR / DAM | Server-Side Rendering — формирование представления на сервере. Digital Asset Management — управление цифровыми ресурсами. |

См. также [стандарт проектирования](../conventions/design.md), [композицию и конфигурацию](../architecture/CONFIGURATION-AND-COMPOSITION.md) и [инварианты владения данными](../architecture/INVARIANTS-AND-SECURITY.md).
