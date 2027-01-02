# Контекст исполнения и общие сервисы (Foundation)

[Все пакеты](README.md) · [`core/foundation`](../../core/foundation)

Связывает модули, аудит, настройки и сообщения с `ExecutionContext`. Область данных передаётся явно. Для разрешения хоста конкретного сайта используйте [Site](site.md).

## Пример

Передайте данные фонового задания в [`ExecutionContextRunner`](../../core/foundation/src/Context/ExecutionContextRunner.php). Текущую эпоху восстановления берите у принимающей стороны.

```php
$result = $runner->runQueueJob($payload, $currentRestoreEpoch, $purpose, $work);
```

## Типичная ошибка и защита

Контекст предыдущей задачи в долгоживущем процессе может открыть данные другого арендатора. Выполняйте работу в пределах `run` или `runQueueJob`. Задание со старой эпохой требует пересмотра после восстановления.

## Стоимость

Переключение контекста может затрагивать подключение к БД. Группируйте работу в пределах одной области, разделяйте ключи кэша разных областей.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/foundation`](../../core/foundation/composer.json) · `foundation` · `module` |
| Провайдеры Laravel | [`Flex\Foundation\CoreServiceProvider`](../../core/foundation/src/CoreServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [kernel](kernel.md) `^2.0`, [outbox](outbox.md) `^2.0`, [sdk](sdk.md) `^2.0` |
| Нужен пакетам | [access](access.md), [admin-kit](admin-kit.md), [custom-fields](custom-fields.md), [dam](dam.md), [extensions](extensions.md), [identity](identity.md), [import-export](import-export.md), [intl](intl.md), [notifications](notifications.md), [operations](operations.md), [panels](panels.md), [runtime](runtime.md), [scheduler](scheduler.md), [search](search.md), [setup](setup.md), [system](system.md), [tenancy](tenancy.md), [tools](tools.md), [webhooks](webhooks.md), [workflow](workflow.md), [bundle](bundle.md), [chat](chat.md), [content](content.md), [forms](forms.md), [media](media.md), [publication](publication.md), [render](render.md), [seo](seo.md), [site](site.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `axiomasoft/tenant ^1.0`, `ext-ctype *`, `ext-filter *`, `illuminate/auth ^13.0`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/events ^13.0`, `illuminate/queue ^13.0`, `illuminate/support ^13.0`, `laravel/framework ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex.php`](../../core/foundation/config/flex.php), [`kernel`](../../core/foundation/src/Config/Internal/MigrationSection.php), [`runtime`](../../core/foundation/src/Config/Internal/RuntimeSection.php), [`settings`](../../core/foundation/src/Config/Internal/SettingsSection.php), [`flex-modules`](../../core/foundation/src/Modules/Discovery/ModuleDiscoverySection.php) |
| Файлы Events | [`DepartmentMoved`](../../core/foundation/src/Departments/Events/DepartmentMoved.php), [`FeatureFlagToggled`](../../core/foundation/src/Features/Events/FeatureFlagToggled.php), [`DomainEvent`](../../core/foundation/src/Messaging/Events/DomainEvent.php), [`SettingChanged`](../../core/foundation/src/Settings/Events/SettingChanged.php) |
| Artisan | [`flex:audit:prune`](../../core/foundation/src/Audit/Internal/PruneAuditLog.php), [`flex:lifecycle`](../../core/foundation/src/Foundation/Internal/Commands/ManageLifecycle.php), [`flex:events:work`](../../core/foundation/src/Messaging/Console/WorkEventsCommand.php), [`flex:messaging:prune`](../../core/foundation/src/Messaging/Internal/Commands/PruneOutboxMessages.php), [`flex:messaging:health`](../../core/foundation/src/Messaging/Internal/Commands/ShowDeliveryHealth.php), [`flex:messaging:prune-pubsub`](../../core/foundation/src/Messaging/Internal/PrunePubSubMessages.php), [`flex:modules:clear`](../../core/foundation/src/Modules/Console/ClearCompiledModulesCommand.php), [`flex:modules:compile`](../../core/foundation/src/Modules/Console/CompileModulesCommand.php), [`flex:settings:rotate-secrets`](../../core/foundation/src/Settings/Console/RotateSettingsSecretsCommand.php) |

### Интерфейсы

- `Audit` · [`AuditLogger`](../../core/foundation/src/Audit/Contracts/AuditLogger.php), [`AuditRetention`](../../core/foundation/src/Audit/Contracts/AuditRetention.php), [`Auditable`](../../core/foundation/src/Audit/Contracts/Auditable.php), [`SynchronousAuditWriter`](../../core/foundation/src/Audit/Contracts/SynchronousAuditWriter.php)
- `Context` · [`AccountConnectionResolver`](../../core/foundation/src/Context/Contracts/AccountConnectionResolver.php), [`CentralWorkRunner`](../../core/foundation/src/Context/Contracts/CentralWorkRunner.php), [`ControlStoreIsolation`](../../core/foundation/src/Context/Contracts/ControlStoreIsolation.php), [`CurrentWorkScope`](../../core/foundation/src/Context/Contracts/CurrentWorkScope.php), [`DataScopeFactory`](../../core/foundation/src/Context/Contracts/DataScopeFactory.php), [`IdentityPasswordRehasher`](../../core/foundation/src/Context/Contracts/IdentityPasswordRehasher.php), [`ImpersonationGuard`](../../core/foundation/src/Context/Contracts/ImpersonationGuard.php), [`ImpersonationService`](../../core/foundation/src/Context/Contracts/ImpersonationService.php), [`NamedWorkPrincipal`](../../core/foundation/src/Context/Contracts/NamedWorkPrincipal.php), [`PhysicalBindingVerifier`](../../core/foundation/src/Context/Contracts/PhysicalBindingVerifier.php), [`Principal`](../../core/foundation/src/Context/Contracts/Principal.php), [`ProviderEffectLedger`](../../core/foundation/src/Context/Contracts/ProviderEffectLedger.php), [`ProviderEffectRecovery`](../../core/foundation/src/Context/Contracts/ProviderEffectRecovery.php), [`ProviderReceiptProjector`](../../core/foundation/src/Context/Contracts/ProviderReceiptProjector.php), [`ProviderRecoveryAuthority`](../../core/foundation/src/Context/Contracts/ProviderRecoveryAuthority.php), [`RevocablePrincipal`](../../core/foundation/src/Context/Contracts/RevocablePrincipal.php), [`ScopeAdmission`](../../core/foundation/src/Context/Contracts/ScopeAdmission.php), [`ScopeAuthority`](../../core/foundation/src/Context/Contracts/ScopeAuthority.php), [`StaffPrincipalLookup`](../../core/foundation/src/Context/Contracts/StaffPrincipalLookup.php), [`StoredWorkIssuer`](../../core/foundation/src/Context/Contracts/StoredWorkIssuer.php), [`StoredWorkRunner`](../../core/foundation/src/Context/Contracts/StoredWorkRunner.php), [`TenancyManager`](../../core/foundation/src/Context/Contracts/TenancyManager.php), [`TenantContextResolver`](../../core/foundation/src/Context/Contracts/TenantContextResolver.php), [`TenantDatabaseLifecycle`](../../core/foundation/src/Context/Contracts/TenantDatabaseLifecycle.php), [`TenantDatabaseProvisioner`](../../core/foundation/src/Context/Contracts/TenantDatabaseProvisioner.php), [`WorkPrincipalAuthority`](../../core/foundation/src/Context/Contracts/WorkPrincipalAuthority.php), [`WorkScopeDirectory`](../../core/foundation/src/Context/Contracts/WorkScopeDirectory.php), [`WorkScopeRunner`](../../core/foundation/src/Context/Contracts/WorkScopeRunner.php), [`WorkspaceScopeProvider`](../../core/foundation/src/Context/Laravel/WorkspaceScopeProvider.php)
- `Data` · [`DataScopeAuthorizer`](../../core/foundation/src/Data/Contracts/DataScopeAuthorizer.php), [`DataScopeCodec`](../../core/foundation/src/Data/Contracts/DataScopeCodec.php), [`FieldUsePolicy`](../../core/foundation/src/Data/Contracts/FieldUsePolicy.php), [`FieldUseSnapshot`](../../core/foundation/src/Data/Contracts/FieldUseSnapshot.php)
- `Departments` · [`DepartmentRepository`](../../core/foundation/src/Departments/Contracts/DepartmentRepository.php)
- `Features` · [`FeatureFlags`](../../core/foundation/src/Features/Contracts/FeatureFlags.php)
- `Foundation` · [`DeploymentOwners`](../../core/foundation/src/Foundation/Contracts/DeploymentOwners.php), [`DoctorCheck`](../../core/foundation/src/Foundation/Contracts/DoctorCheck.php), [`DoctorWarningCheck`](../../core/foundation/src/Foundation/Contracts/DoctorWarningCheck.php), [`LifecycleInventory`](../../core/foundation/src/Foundation/Contracts/LifecycleInventory.php), [`LifecyclePlans`](../../core/foundation/src/Foundation/Contracts/LifecyclePlans.php), [`ModuleReferences`](../../core/foundation/src/Foundation/Contracts/ModuleReferences.php), [`ModuleTableReferences`](../../core/foundation/src/Foundation/Contracts/ModuleTableReferences.php), [`ProviderRemovalGate`](../../core/foundation/src/Foundation/Contracts/ProviderRemovalGate.php), [`ReferenceAdmission`](../../core/foundation/src/Foundation/Contracts/ReferenceAdmission.php), [`ReferenceCleanup`](../../core/foundation/src/Foundation/Contracts/ReferenceCleanup.php), [`ReferenceExclusion`](../../core/foundation/src/Foundation/Contracts/ReferenceExclusion.php), [`ReferenceOwners`](../../core/foundation/src/Foundation/Contracts/ReferenceOwners.php)
- `Invocation` · [`OperationHandler`](../../core/foundation/src/Invocation/Contracts/OperationHandler.php), [`RequestContext`](../../core/foundation/src/Invocation/Contracts/RequestContext.php)
- `Messaging` · [`BrokerDeliverySource`](../../core/foundation/src/Messaging/Contracts/BrokerDeliverySource.php), [`BrokerReceiver`](../../core/foundation/src/Messaging/Contracts/BrokerReceiver.php), [`Cancellable`](../../core/foundation/src/Messaging/Contracts/Cancellable.php), [`CloudEventCodec`](../../core/foundation/src/Messaging/Contracts/CloudEventCodec.php), [`DurableMessagePublisher`](../../core/foundation/src/Messaging/Contracts/DurableMessagePublisher.php), [`DurablePayload`](../../core/foundation/src/Messaging/Contracts/DurablePayload.php), [`Inbox`](../../core/foundation/src/Messaging/Contracts/Inbox.php), [`MessageContractRegistry`](../../core/foundation/src/Messaging/Contracts/MessageContractRegistry.php), [`MessagePublisher`](../../core/foundation/src/Messaging/Contracts/MessagePublisher.php), [`OutboxEventConsumer`](../../core/foundation/src/Messaging/Contracts/OutboxEventConsumer.php), [`OutboxHealthReader`](../../core/foundation/src/Messaging/Contracts/OutboxHealthReader.php), [`PubSub`](../../core/foundation/src/Messaging/Contracts/PubSub.php), [`TraceContextBridge`](../../core/foundation/src/Messaging/Contracts/TraceContextBridge.php), [`WorkerRuntime`](../../core/foundation/src/Messaging/Contracts/WorkerRuntime.php)
- `Modules` · [`ModuleStateStore`](../../core/foundation/src/Modules/Contracts/ModuleStateStore.php), [`WithBlocks`](../../core/foundation/src/Modules/Contracts/WithBlocks.php), [`WithBlueprints`](../../core/foundation/src/Modules/Contracts/WithBlueprints.php), [`WithCompileTimeDiscovery`](../../core/foundation/src/Modules/Contracts/WithCompileTimeDiscovery.php), [`WithEvents`](../../core/foundation/src/Modules/Contracts/WithEvents.php), [`WithOperations`](../../core/foundation/src/Modules/Contracts/WithOperations.php), [`WithPanelContributions`](../../core/foundation/src/Modules/Contracts/WithPanelContributions.php), [`WithPermissions`](../../core/foundation/src/Modules/Contracts/WithPermissions.php), [`WithPublicationPolicies`](../../core/foundation/src/Modules/Contracts/WithPublicationPolicies.php), [`WithRoutes`](../../core/foundation/src/Modules/Contracts/WithRoutes.php)
- `Observability` · [`OperationObserver`](../../core/foundation/src/Observability/Contracts/OperationObserver.php), [`TracePropagation`](../../core/foundation/src/Observability/Contracts/TracePropagation.php)
- `Recovery` · [`RestoreEpochListener`](../../core/foundation/src/Recovery/Contracts/RestoreEpochListener.php), [`RestrictionOwner`](../../core/foundation/src/Recovery/Contracts/RestrictionOwner.php)
- `Scheduling` · [`DueWakeupHandler`](../../core/foundation/src/Scheduling/Contracts/DueWakeupHandler.php), [`DueWakeupSource`](../../core/foundation/src/Scheduling/Contracts/DueWakeupSource.php), [`DueWakeupSweeper`](../../core/foundation/src/Scheduling/Contracts/DueWakeupSweeper.php), [`WakeupReader`](../../core/foundation/src/Scheduling/Contracts/WakeupReader.php), [`WakeupScheduleHint`](../../core/foundation/src/Scheduling/Contracts/WakeupScheduleHint.php), [`WakeupScheduler`](../../core/foundation/src/Scheduling/Contracts/WakeupScheduler.php)
- `Settings` · [`SettingsRepository`](../../core/foundation/src/Settings/Contracts/SettingsRepository.php)
- `Storage` · [`TenantStorage`](../../core/foundation/src/Storage/Contracts/TenantStorage.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_010040_create_sys_settings.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010040_create_sys_settings.php) | `sys_settings` |
| [`tenant/2026_10_01_010050_create_sys_audit_log.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010050_create_sys_audit_log.php) | `sys_audit_log` |
| [`tenant/2026_10_01_010060_create_sys_feature_flags.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010060_create_sys_feature_flags.php) | `sys_feature_flags` |
| [`tenant/2026_10_01_010070_create_sys_feature_overrides.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010070_create_sys_feature_overrides.php) | `sys_feature_overrides` |
| [`tenant/2026_10_01_010080_create_sys_departments.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010080_create_sys_departments.php) | `sys_departments` |
| [`tenant/2026_10_01_010090_create_sys_department_user.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010090_create_sys_department_user.php) | `sys_department_user` |
| [`tenant/2026_10_01_010100_create_sys_pubsub_messages.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010100_create_sys_pubsub_messages.php) | `sys_pubsub_messages` |
| [`tenant/2026_10_01_010110_create_sys_pubsub_cursors.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010110_create_sys_pubsub_cursors.php) | `sys_pubsub_cursors` |
| [`tenant/2026_10_01_010120_create_sys_outbox_events.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010120_create_sys_outbox_events.php) | — |
| [`tenant/2026_10_01_010140_create_sys_lifecycle_plans.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010140_create_sys_lifecycle_plans.php) | `sys_lifecycle_plans` |
| [`tenant/2026_10_01_010150_create_sys_lifecycle_locks.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010150_create_sys_lifecycle_locks.php) | `sys_lifecycle_locks` |
| [`tenant/2026_10_01_010995_add_lookup_indexes.php`](../../core/foundation/database/migrations/tenant/2026_10_01_010995_add_lookup_indexes.php) | — |
| [`tenant/2026_12_30_010045_harden_sys_settings.php`](../../core/foundation/database/migrations/tenant/2026_12_30_010045_harden_sys_settings.php) | — |
| [`tenant/2026_12_31_010050_add_sys_settings_lookup_indexes.php`](../../core/foundation/database/migrations/tenant/2026_12_31_010050_add_sys_settings_lookup_indexes.php) | — |

<details>
<summary>Связанные тесты (124)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php`](../../tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Access/AssembledAuthorizationTest.php`](../../tests/Feature/Access/AssembledAuthorizationTest.php)
- [`tests/Feature/Access/CoreAccessShrinkAndAzGuardTest.php`](../../tests/Feature/Access/CoreAccessShrinkAndAzGuardTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Chat/ChatAuditFixesTest.php`](../../tests/Feature/Chat/ChatAuditFixesTest.php)
- [`tests/Feature/Chat/ChatStandaloneTest.php`](../../tests/Feature/Chat/ChatStandaloneTest.php)
- [`tests/Feature/Content/BlueprintAstVerifierTest.php`](../../tests/Feature/Content/BlueprintAstVerifierTest.php)
- [`tests/Feature/Content/DraftRoundTripTest.php`](../../tests/Feature/Content/DraftRoundTripTest.php)
- [`tests/Feature/Content/ReferenceMultisetTest.php`](../../tests/Feature/Content/ReferenceMultisetTest.php)
- [`tests/Feature/Content/SaveDraftTest.php`](../../tests/Feature/Content/SaveDraftTest.php)
- [`tests/Feature/Core/AmbientContextIsolationTest.php`](../../tests/Feature/Core/AmbientContextIsolationTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledIntlLocaleTest.php`](../../tests/Feature/Core/AssembledIntlLocaleTest.php)
- [`tests/Feature/Core/AssembledModularBoxTest.php`](../../tests/Feature/Core/AssembledModularBoxTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledRuntimeConfigTest.php`](../../tests/Feature/Core/AssembledRuntimeConfigTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Core/CascadeSettingsSecurityTest.php`](../../tests/Feature/Core/CascadeSettingsSecurityTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Core/OctaneContextLeakTest.php`](../../tests/Feature/Core/OctaneContextLeakTest.php)
- [`tests/Feature/Core/SearchAndSettingsIndexPlanPg17Test.php`](../../tests/Feature/Core/SearchAndSettingsIndexPlanPg17Test.php)
- [`tests/Feature/Core/SiteSettingsCascadeTest.php`](../../tests/Feature/Core/SiteSettingsCascadeTest.php)
- [`tests/Feature/Core/TenantPostgresProfileTest.php`](../../tests/Feature/Core/TenantPostgresProfileTest.php)
- [`tests/Feature/Core/WebhooksHardeningPg17Test.php`](../../tests/Feature/Core/WebhooksHardeningPg17Test.php)
- [`tests/Feature/Extensions/AssembledExtensionWorkerTest.php`](../../tests/Feature/Extensions/AssembledExtensionWorkerTest.php)
- [`tests/Feature/Filament/AzGuardPluginEnabledTest.php`](../../tests/Feature/Filament/AzGuardPluginEnabledTest.php)
- [`tests/Feature/Filament/OptimisticLockBeforeSaveTest.php`](../../tests/Feature/Filament/OptimisticLockBeforeSaveTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Filament/WidgetFaultIsolationTest.php`](../../tests/Feature/Filament/WidgetFaultIsolationTest.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Feature/Media/MediaFocalCropAndCacheTest.php`](../../tests/Feature/Media/MediaFocalCropAndCacheTest.php)
- [`tests/Feature/Media/MediaIsolationAndRevokeTest.php`](../../tests/Feature/Media/MediaIsolationAndRevokeTest.php)
- [`tests/Feature/Media/MediaPublicStaticContractTest.php`](../../tests/Feature/Media/MediaPublicStaticContractTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/Modules/ConflictDetectorTest.php`](../../tests/Feature/Modules/ConflictDetectorTest.php)
- [`tests/Feature/Modules/ModuleCompilationOfflineTest.php`](../../tests/Feature/Modules/ModuleCompilationOfflineTest.php)
- [`tests/Feature/Modules/OctaneModuleStateEpochTest.php`](../../tests/Feature/Modules/OctaneModuleStateEpochTest.php)
- [`tests/Feature/OperationParityTest.php`](../../tests/Feature/OperationParityTest.php)
- [`tests/Feature/Operations/AssembledOperationParityTest.php`](../../tests/Feature/Operations/AssembledOperationParityTest.php)
- [`tests/Feature/Operations/IdempotencyDraft09Test.php`](../../tests/Feature/Operations/IdempotencyDraft09Test.php)
- [`tests/Feature/Operations/LocalFastReadDefaultDenyTest.php`](../../tests/Feature/Operations/LocalFastReadDefaultDenyTest.php)
- [`tests/Feature/Operations/OpenApiSplitAndParityTest.php`](../../tests/Feature/Operations/OpenApiSplitAndParityTest.php)
- [`tests/Feature/Performance/QueryBudgetTest.php`](../../tests/Feature/Performance/QueryBudgetTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Publication/ChannelParityTest.php`](../../tests/Feature/Publication/ChannelParityTest.php)
- [`tests/Feature/Publication/DynamicPageCacheTest.php`](../../tests/Feature/Publication/DynamicPageCacheTest.php)
- [`tests/Feature/Publication/RouteKeyBoundAndLocaleTest.php`](../../tests/Feature/Publication/RouteKeyBoundAndLocaleTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/PublicationRaceTest.php`](../../tests/Feature/PublicationRaceTest.php)
- [`tests/Feature/Render/BlockReleaseCommandTest.php`](../../tests/Feature/Render/BlockReleaseCommandTest.php)
- [`tests/Feature/Render/RenderZeroJsZeroScanTest.php`](../../tests/Feature/Render/RenderZeroJsZeroScanTest.php)
- [`tests/Feature/Schema/TransactionalDdlRollbackTest.php`](../../tests/Feature/Schema/TransactionalDdlRollbackTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Seo/SettingsFormSecretTest.php`](../../tests/Feature/Seo/SettingsFormSecretTest.php)
- [`tests/Feature/Site/AppSiteBackfillAndRoutingTest.php`](../../tests/Feature/Site/AppSiteBackfillAndRoutingTest.php)
- [`tests/Feature/Site/HostHeaderInjectionTest.php`](../../tests/Feature/Site/HostHeaderInjectionTest.php)
- [`tests/Feature/Site/SiteRequestContextTest.php`](../../tests/Feature/Site/SiteRequestContextTest.php)
- [`tests/Feature/System/AssembledRecoveryOwnersTest.php`](../../tests/Feature/System/AssembledRecoveryOwnersTest.php)
- [`tests/Feature/System/RecoveryAndReleaseCliTest.php`](../../tests/Feature/System/RecoveryAndReleaseCliTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Tools/AssembledMcpHttpAuthTest.php`](../../tests/Feature/Tools/AssembledMcpHttpAuthTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Feature/Tools/TypedDeclaredToolTest.php`](../../tests/Feature/Tools/TypedDeclaredToolTest.php)
- [`tests/Unit/Chat/SiteChatContextTest.php`](../../tests/Unit/Chat/SiteChatContextTest.php)
- [`tests/Unit/Content/BlueprintsAndTypeGenTest.php`](../../tests/Unit/Content/BlueprintsAndTypeGenTest.php)
- [`tests/Unit/Content/CollectReferencesTest.php`](../../tests/Unit/Content/CollectReferencesTest.php)
- [`tests/Unit/Content/MediaPickerControllerTest.php`](../../tests/Unit/Content/MediaPickerControllerTest.php)
- [`tests/Unit/Content/PageCreationTest.php`](../../tests/Unit/Content/PageCreationTest.php)
- [`tests/Unit/Content/SavePageDraftOperationTest.php`](../../tests/Unit/Content/SavePageDraftOperationTest.php)
- [`tests/Unit/Content/ValidateDocumentTest.php`](../../tests/Unit/Content/ValidateDocumentTest.php)
- [`tests/Unit/Core/Access/AccessConfigurationTest.php`](../../tests/Unit/Core/Access/AccessConfigurationTest.php)
- [`tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php`](../../tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php)
- [`tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php`](../../tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php)
- [`tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php`](../../tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php)
- [`tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php`](../../tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php)
- [`tests/Unit/Core/ConfigurationTest.php`](../../tests/Unit/Core/ConfigurationTest.php)
- [`tests/Unit/Core/Foundation/CascadeSettingsQueryCountTest.php`](../../tests/Unit/Core/Foundation/CascadeSettingsQueryCountTest.php)
- [`tests/Unit/Core/Foundation/ModuleInventoryTest.php`](../../tests/Unit/Core/Foundation/ModuleInventoryTest.php)
- [`tests/Unit/Core/Foundation/SettingsFlagsDtoTest.php`](../../tests/Unit/Core/Foundation/SettingsFlagsDtoTest.php)
- [`tests/Unit/Core/Operations/ApiDiscoveryTest.php`](../../tests/Unit/Core/Operations/ApiDiscoveryTest.php)
- [`tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php`](../../tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php)
- [`tests/Unit/Core/Operations/OperationBindingTest.php`](../../tests/Unit/Core/Operations/OperationBindingTest.php)
- [`tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php`](../../tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Core/Operations/TypedOperationTest.php`](../../tests/Unit/Core/Operations/TypedOperationTest.php)
- [`tests/Unit/Core/Outbox/MessagingMigrationTest.php`](../../tests/Unit/Core/Outbox/MessagingMigrationTest.php)
- [`tests/Unit/Core/Outbox/StoredEventTest.php`](../../tests/Unit/Core/Outbox/StoredEventTest.php)
- [`tests/Unit/Core/Panels/FlexGlobalSearchProviderTest.php`](../../tests/Unit/Core/Panels/FlexGlobalSearchProviderTest.php)
- [`tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php`](../../tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Core/ProviderDeliveryTest.php`](../../tests/Unit/Core/ProviderDeliveryTest.php)
- [`tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php`](../../tests/Unit/Core/Runtime/AppBootstrapAndTopologyTest.php)
- [`tests/Unit/Core/Runtime/CellBootstrapTest.php`](../../tests/Unit/Core/Runtime/CellBootstrapTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Core/Runtime/RuntimeHardeningTest.php`](../../tests/Unit/Core/Runtime/RuntimeHardeningTest.php)
- [`tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php`](../../tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php)
- [`tests/Unit/Core/Tenancy/TenancyConfigurationTest.php`](../../tests/Unit/Core/Tenancy/TenancyConfigurationTest.php)
- [`tests/Unit/Core/Tools/McpHardeningTest.php`](../../tests/Unit/Core/Tools/McpHardeningTest.php)
- [`tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php`](../../tests/Unit/Core/Webhooks/WebhookOperationTypedTest.php)
- [`tests/Unit/Extensions/HandlerPolicyTest.php`](../../tests/Unit/Extensions/HandlerPolicyTest.php)
- [`tests/Unit/Forms/PresentFormTest.php`](../../tests/Unit/Forms/PresentFormTest.php)
- [`tests/Unit/Media/MediaSecurityUploadTest.php`](../../tests/Unit/Media/MediaSecurityUploadTest.php)
- [`tests/Unit/Publication/CompileRoutesTest.php`](../../tests/Unit/Publication/CompileRoutesTest.php)
- [`tests/Unit/Publication/LaravelPageCacheTest.php`](../../tests/Unit/Publication/LaravelPageCacheTest.php)
- [`tests/Unit/Publication/ManifestMemoTest.php`](../../tests/Unit/Publication/ManifestMemoTest.php)
- [`tests/Unit/Publication/ModernCmsCapabilitiesTest.php`](../../tests/Unit/Publication/ModernCmsCapabilitiesTest.php)
- [`tests/Unit/Publication/PublishedPageSearchTest.php`](../../tests/Unit/Publication/PublishedPageSearchTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)
- [`tests/Unit/Publication/ScheduledReleaseHandlerTest.php`](../../tests/Unit/Publication/ScheduledReleaseHandlerTest.php)
- [`tests/Unit/Publication/SnapshotNormalizerTest.php`](../../tests/Unit/Publication/SnapshotNormalizerTest.php)
- [`tests/Unit/Render/RenderPagePerformanceAndTamperTest.php`](../../tests/Unit/Render/RenderPagePerformanceAndTamperTest.php)
- [`tests/Unit/Setup/VerifiedInstallTest.php`](../../tests/Unit/Setup/VerifiedInstallTest.php)
- [`tests/Unit/System/WriteBarrierTest.php`](../../tests/Unit/System/WriteBarrierTest.php)

</details>

<!-- package-reference:end -->
