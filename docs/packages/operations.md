# Выполнение операций (Operation Bus)

[Все пакеты](README.md) · [`core/operations`](../../core/operations)

Связывает описание операции, полномочия, бюджет, аудит и идемпотентность с локальным или удалённым исполнением. Обработчик и правила предметной области предоставляет модуль.

## Пример

Вызовите [`OperationBus`](../../core/operations/src/OperationBus.php) с проверенным `OperationInvocation`. Для повторной попытки той же команды сохраните прежний ключ.

```php
$result = $bus->dispatch($invocation, $executionContext, $idempotencyKey);
```

Для локального курсора без команды в каталоге используйте [OrderingFactory::forCursor](../../core/operations/src/Pagination/Laravel/OrderingFactory.php). Укажите ID для диагностики, версию порядка, поля с типами в порядке сортировки и последний уникальный ключ. Направление по умолчанию — asc. Для объявлений из реестра остаётся fromOperations. [Пример в Webhooks](webhooks.md).

## Типичная ошибка и защита

Вызов `wire:*` внутри открытой транзакции всегда блокирует [BusInTransactionGuard](../../core/operations/src/Bus/BusInTransactionGuard.php). Локально он допускает чтение, вложенный переход и явное исключение `AllowInTransaction`. Вызывайте шину за пределами транзакции владельца. Сохраняйте проверки субъекта, включая ограничение действий ИИ-агента.

## Стоимость

Учитывайте резервирование бюджета и журнал идемпотентности. При [Wire](wire.md) к ним добавляется сетевой обмен. Замеряйте оставшийся срок запроса до удалённого вызова.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/operations`](../../core/operations/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Operations\OperationsServiceProvider`](../../core/operations/src/OperationsServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [sdk](sdk.md) `^2.0`, [wire](wire.md) `^2.0` |
| Нужен пакетам | [extensions](extensions.md), [runtime](runtime.md), [tools](tools.md), [webhooks](webhooks.md), [forms](forms.md), [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `ext-filter *`, `ext-mbstring *`, `illuminate/auth ^13.0`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/http ^13.0`, `illuminate/support ^13.0`, `illuminate/validation ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0`, `symfony/http-kernel ^7.2\|^8.0` |
| Конфигурация | [`flex-operations.php`](../../core/operations/config/flex-operations.php) |
| Artisan | [`flex:operations:bulk-work`](../../core/operations/src/Bulk/Internal/Commands/WorkBulkOperations.php), [`flex:operations:prune`](../../core/operations/src/Laravel/Commands/PruneApiOperations.php), [`flex:op:run`](../../core/operations/src/Laravel/Commands/RunOperationCommand.php), [`flex:operations:snapshot`](../../core/operations/src/OpenApi/Internal/Commands/WriteApiSnapshots.php) |

### Интерфейсы

- `Authorization` · [`ClientScopeAuthorizer`](../../core/operations/src/Authorization/Contracts/ClientScopeAuthorizer.php), [`OperationAuthorizer`](../../core/operations/src/Authorization/Contracts/OperationAuthorizer.php), [`OperationFieldAuthorizer`](../../core/operations/src/Authorization/Contracts/OperationFieldAuthorizer.php), [`OperationResourceAuthorizer`](../../core/operations/src/Authorization/Contracts/OperationResourceAuthorizer.php), [`PrincipalResolver`](../../core/operations/src/Authorization/Contracts/PrincipalResolver.php), [`ReplayAuthorizer`](../../core/operations/src/Authorization/Contracts/ReplayAuthorizer.php)
- `Bulk` · [`BulkDraftFactory`](../../core/operations/src/Bulk/Contracts/BulkDraftFactory.php), [`BulkExecutor`](../../core/operations/src/Bulk/Contracts/BulkExecutor.php), [`BulkOperationStore`](../../core/operations/src/Bulk/Contracts/BulkOperationStore.php), [`BulkOwner`](../../core/operations/src/Bulk/Contracts/BulkOwner.php), [`BulkTargetResolver`](../../core/operations/src/Bulk/Contracts/BulkTargetResolver.php)
- `Bus` · [`BusTransport`](../../core/operations/src/Bus/BusTransport.php), [`OperationRouteResolver`](../../core/operations/src/Bus/OperationRouteResolver.php)
- `Cost` · [`BudgetExecution`](../../core/operations/src/Cost/Contracts/BudgetExecution.php), [`BudgetReservation`](../../core/operations/src/Cost/Contracts/BudgetReservation.php), [`DurableOperationBudget`](../../core/operations/src/Cost/Contracts/DurableOperationBudget.php), [`OperationBudget`](../../core/operations/src/Cost/Contracts/OperationBudget.php), [`OperationCostEstimator`](../../core/operations/src/Cost/Contracts/OperationCostEstimator.php)
- `Definition` · [`OperationRegistry`](../../core/operations/src/Definition/Contracts/OperationRegistry.php), [`SchemaContributor`](../../core/operations/src/Definition/Contracts/SchemaContributor.php)
- `Errors` · [`ErrorMapping`](../../core/operations/src/Errors/Contracts/ErrorMapping.php), [`ResponseSerializer`](../../core/operations/src/Errors/Contracts/ResponseSerializer.php)
- `Idempotency` · [`IdempotencyStore`](../../core/operations/src/Idempotency/Contracts/IdempotencyStore.php)
- `Invocation` · [`ClientRequestContext`](../../core/operations/src/Invocation/Contracts/ClientRequestContext.php), [`ContextResolver`](../../core/operations/src/Invocation/Contracts/ContextResolver.php), [`EffectiveCapabilities`](../../core/operations/src/Invocation/Contracts/EffectiveCapabilities.php), [`OperationAcceptance`](../../core/operations/src/Invocation/Contracts/OperationAcceptance.php), [`OperationInputAdmission`](../../core/operations/src/Invocation/Contracts/OperationInputAdmission.php), [`OperationInvoker`](../../core/operations/src/Invocation/Contracts/OperationInvoker.php), [`RequestContextProvider`](../../core/operations/src/Invocation/Contracts/RequestContextProvider.php), [`TransactionalOperationInvoker`](../../core/operations/src/Invocation/Contracts/TransactionalOperationInvoker.php)
- `Laravel` · [`HttpOperationDispatcher`](../../core/operations/src/Laravel/Contracts/HttpOperationDispatcher.php)
- `Metadata` · [`EntityMetadata`](../../core/operations/src/Metadata/Contracts/EntityMetadata.php), [`MetadataOperation`](../../core/operations/src/Metadata/Contracts/MetadataOperation.php)
- `OpenApi` · [`ContractSnapshotSection`](../../core/operations/src/OpenApi/Contracts/ContractSnapshotSection.php), [`OpenApiDocuments`](../../core/operations/src/OpenApi/Contracts/OpenApiDocuments.php)
- `Pagination` · [`CursorCodec`](../../core/operations/src/Pagination/Contracts/CursorCodec.php), [`CursorKeyring`](../../core/operations/src/Pagination/Contracts/CursorKeyring.php), [`OrderingRegistry`](../../core/operations/src/Pagination/Contracts/OrderingRegistry.php)
- `Versioning` · [`ApiProfiles`](../../core/operations/src/Versioning/Contracts/ApiProfiles.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`budget/2026_10_01_050010_create_sys_api_budget_buckets.php`](../../core/operations/database/migrations/budget/2026_10_01_050010_create_sys_api_budget_buckets.php) | `sys_api_budget_buckets` |
| [`budget/2026_10_01_050020_create_sys_api_budget_reservations.php`](../../core/operations/database/migrations/budget/2026_10_01_050020_create_sys_api_budget_reservations.php) | `sys_api_budget_reservations` |
| [`tenant/2026_10_01_050020_create_sys_api_idempotency.php`](../../core/operations/database/migrations/tenant/2026_10_01_050020_create_sys_api_idempotency.php) | `sys_api_idempotency` |
| [`tenant/2026_10_01_050030_create_sys_api_bulk_operations.php`](../../core/operations/database/migrations/tenant/2026_10_01_050030_create_sys_api_bulk_operations.php) | `sys_api_bulk_operations` |

<details>
<summary>Связанные тесты (32)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledModularBoxTest.php`](../../tests/Feature/Core/AssembledModularBoxTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Core/WebhooksHardeningPg17Test.php`](../../tests/Feature/Core/WebhooksHardeningPg17Test.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/OperationParityTest.php`](../../tests/Feature/OperationParityTest.php)
- [`tests/Feature/Operations/AssembledOperationParityTest.php`](../../tests/Feature/Operations/AssembledOperationParityTest.php)
- [`tests/Feature/Operations/IdempotencyDraft09Test.php`](../../tests/Feature/Operations/IdempotencyDraft09Test.php)
- [`tests/Feature/Operations/LocalFastReadDefaultDenyTest.php`](../../tests/Feature/Operations/LocalFastReadDefaultDenyTest.php)
- [`tests/Feature/Operations/OpenApiSplitAndParityTest.php`](../../tests/Feature/Operations/OpenApiSplitAndParityTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Publication/ChannelParityTest.php`](../../tests/Feature/Publication/ChannelParityTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Feature/Tools/TypedDeclaredToolTest.php`](../../tests/Feature/Tools/TypedDeclaredToolTest.php)
- [`tests/Unit/Content/SavePageDraftOperationTest.php`](../../tests/Unit/Content/SavePageDraftOperationTest.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/Operations/ApiDiscoveryTest.php`](../../tests/Unit/Core/Operations/ApiDiscoveryTest.php)
- [`tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php`](../../tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php)
- [`tests/Unit/Core/Operations/OperationBindingTest.php`](../../tests/Unit/Core/Operations/OperationBindingTest.php)
- [`tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php`](../../tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Operations/TypedOperationTest.php`](../../tests/Unit/Core/Operations/TypedOperationTest.php)
- [`tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php`](../../tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php)
- [`tests/Unit/Core/Tools/McpHardeningTest.php`](../../tests/Unit/Core/Tools/McpHardeningTest.php)
- [`tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php`](../../tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)

</details>

<!-- package-reference:end -->
