# Приложение к CA-06: список файлов

[Задача](CA-06-delete-unreferenced.md) · 89 файлов, 8 206 строк. Список перепроверен после узлов A–L. Перед удалением повторите поиск имени.

**`core/admin-kit`**, 247 строк

- [`Components/EntitySelectorField.php`](../../../core/admin-kit/src/Components/EntitySelectorField.php) 21
- [`Components/FlexApprovalBanner.php`](../../../core/admin-kit/src/Components/FlexApprovalBanner.php) 24
- [`Components/FlexBulkAction.php`](../../../core/admin-kit/src/Components/FlexBulkAction.php) 30
- [`Components/FlexDiffViewer.php`](../../../core/admin-kit/src/Components/FlexDiffViewer.php) 28
- [`Components/FlexEmptyState.php`](../../../core/admin-kit/src/Components/FlexEmptyState.php) 24
- [`Components/FlexSavedViewBar.php`](../../../core/admin-kit/src/Components/FlexSavedViewBar.php) 27
- [`Components/FlexStatCard.php`](../../../core/admin-kit/src/Components/FlexStatCard.php) 25
- [`Foundation/FlexCluster.php`](../../../core/admin-kit/src/Foundation/FlexCluster.php) 17
- [`Foundation/FlexSlideOver.php`](../../../core/admin-kit/src/Foundation/FlexSlideOver.php) 39
- [`Foundation/FlexWidget.php`](../../../core/admin-kit/src/Foundation/FlexWidget.php) 12

**`core/custom-fields`**, 131 строк

- [`Query/Internal/PostgresFieldMatches.php`](../../../core/custom-fields/src/Query/Internal/PostgresFieldMatches.php) 131

**`core/foundation`**, 1675 строк

- [`Data/Internal/CallableDataScopeAuthorizer.php`](../../../core/foundation/src/Data/Internal/CallableDataScopeAuthorizer.php) 28
- [`Errors/Laravel/ErrorCatalogueFactory.php`](../../../core/foundation/src/Errors/Laravel/ErrorCatalogueFactory.php) 63
- [`Errors/Tooling/ErrorSourceScanner.php`](../../../core/foundation/src/Errors/Tooling/ErrorSourceScanner.php) 124
- [`Foundation/Tooling/SourceType.php`](../../../core/foundation/src/Foundation/Tooling/SourceType.php) 48
- [`Foundation/Tooling/SurfaceDiagnostic.php`](../../../core/foundation/src/Foundation/Tooling/SurfaceDiagnostic.php) 27
- [`Foundation/Tooling/SurfaceReport.php`](../../../core/foundation/src/Foundation/Tooling/SurfaceReport.php) 60
- [`Foundation/Tooling/SurfaceScanner.php`](../../../core/foundation/src/Foundation/Tooling/SurfaceScanner.php) 1177
- [`Messaging/Internal/OpenTelemetryTraceContextBridge.php`](../../../core/foundation/src/Messaging/Internal/OpenTelemetryTraceContextBridge.php) 33
- [`Observability/Internal/PsrLogOperationObserver.php`](../../../core/foundation/src/Observability/Internal/PsrLogOperationObserver.php) 115

**`core/intl`**, 531 строк

- [`Territory/Internal/Address/AddressSuggestGuard.php`](../../../core/intl/src/Territory/Internal/Address/AddressSuggestGuard.php) 81
- [`Territory/Internal/Address/FixtureAddressSuggestProvider.php`](../../../core/intl/src/Territory/Internal/Address/FixtureAddressSuggestProvider.php) 113
- [`Territory/Internal/Address/MapAddressSuggestProvider.php`](../../../core/intl/src/Territory/Internal/Address/MapAddressSuggestProvider.php) 70
- [`Territory/Internal/Address/UnsupportedAddressSuggestProvider.php`](../../../core/intl/src/Territory/Internal/Address/UnsupportedAddressSuggestProvider.php) 38
- [`Territory/Internal/Reference/AbstractFixtureReferenceProvider.php`](../../../core/intl/src/Territory/Internal/Reference/AbstractFixtureReferenceProvider.php) 181
- [`Territory/Internal/Reference/BoxesReferenceProvider.php`](../../../core/intl/src/Territory/Internal/Reference/BoxesReferenceProvider.php) 24
- [`Territory/Internal/Reference/CompactReferenceProvider.php`](../../../core/intl/src/Territory/Internal/Reference/CompactReferenceProvider.php) 24

**`core/kernel`**, 107 строк

- [`Database/ScopedDatabasePort.php`](../../../core/kernel/src/Database/ScopedDatabasePort.php) 28
- [`Entitlements/EntitlementCheckRequest.php`](../../../core/kernel/src/Entitlements/EntitlementCheckRequest.php) 29
- [`Entitlements/LocalEntityCapPort.php`](../../../core/kernel/src/Entitlements/LocalEntityCapPort.php) 13
- [`Entitlements/PreparedEntityCap.php`](../../../core/kernel/src/Entitlements/PreparedEntityCap.php) 13
- [`KernelServiceProvider.php`](../../../core/kernel/src/KernelServiceProvider.php) 24

**`core/operations`**, 44 строк

- [`Authorization/Internal/DenyClientScopeAuthorizer.php`](../../../core/operations/src/Authorization/Internal/DenyClientScopeAuthorizer.php) 22
- [`Authorization/Internal/DenyPrincipalResolver.php`](../../../core/operations/src/Authorization/Internal/DenyPrincipalResolver.php) 22

**`core/outbox`**, 1330 строк

- [`DirtySet/ActiveAccountTarget.php`](../../../core/outbox/src/DirtySet/ActiveAccountTarget.php) 36
- [`DirtySet/DirtySetClaim.php`](../../../core/outbox/src/DirtySet/DirtySetClaim.php) 19
- [`DirtySet/FaultIsolatedWorkerLoop.php`](../../../core/outbox/src/DirtySet/FaultIsolatedWorkerLoop.php) 141
- [`DirtySet/ReconciliationSweeper.php`](../../../core/outbox/src/DirtySet/ReconciliationSweeper.php) 161
- [`DirtySet/RedisDirtySetCoordinator.php`](../../../core/outbox/src/DirtySet/RedisDirtySetCoordinator.php) 345
- [`DirtySet/SweepReport.php`](../../../core/outbox/src/DirtySet/SweepReport.php) 23
- [`DirtySet/TenantQuarantinePolicy.php`](../../../core/outbox/src/DirtySet/TenantQuarantinePolicy.php) 152
- [`DirtySet/TenantSliceResult.php`](../../../core/outbox/src/DirtySet/TenantSliceResult.php) 17
- [`DirtySet/WorkerStepResult.php`](../../../core/outbox/src/DirtySet/WorkerStepResult.php) 46
- [`Intent/WireRemoteCustodyTransport.php`](../../../core/outbox/src/Intent/WireRemoteCustodyTransport.php) 55
- [`Routing/OutboxConsumerNames.php`](../../../core/outbox/src/Routing/OutboxConsumerNames.php) 92
- [`Transport/NatsJetStreamTriggerSeam.php`](../../../core/outbox/src/Transport/NatsJetStreamTriggerSeam.php) 194
- [`Transport/NatsPublishBridgeInterface.php`](../../../core/outbox/src/Transport/NatsPublishBridgeInterface.php) 13
- [`Writer/NullTransportPublisher.php`](../../../core/outbox/src/Writer/NullTransportPublisher.php) 36

**`core/runtime`**, 1290 строк

- [`Apps/AppRegistry.php`](../../../core/runtime/src/Apps/AppRegistry.php) 91
- [`Tenancy/CellAdmissionExchange.php`](../../../core/runtime/src/Tenancy/CellAdmissionExchange.php) 114
- [`Tenancy/CellHttpTenantAdmission.php`](../../../core/runtime/src/Tenancy/CellHttpTenantAdmission.php) 184
- [`Tenancy/PostgresBindingAccess.php`](../../../core/runtime/src/Tenancy/PostgresBindingAccess.php) 29
- [`Tenancy/QueueBoundaryFactory.php`](../../../core/runtime/src/Tenancy/QueueBoundaryFactory.php) 610
- [`Tenancy/TenantBindingAdapter.php`](../../../core/runtime/src/Tenancy/TenantBindingAdapter.php) 225
- [`Tenancy/TenantRefBridge.php`](../../../core/runtime/src/Tenancy/TenantRefBridge.php) 37

**`core/search`**, 21 строк

- [`Integration/Intl/Internal/TranslationRevision.php`](../../../core/search/src/Integration/Intl/Internal/TranslationRevision.php) 21

**`core/system`**, 101 строк

- [`Recovery/MediaRestrictionJournalAdapter.php`](../../../core/system/src/Recovery/MediaRestrictionJournalAdapter.php) 101

**`core/tenancy`**, 2280 строк

- [`Account/Internal/Models/AccountExport.php`](../../../core/tenancy/src/Account/Internal/Models/AccountExport.php) 60
- [`Identity/Internal/Membership/ManagementIdentityHydrator.php`](../../../core/tenancy/src/Identity/Internal/Membership/ManagementIdentityHydrator.php) 145
- [`Membership/Internal/Credentials/CredentialCookieQueue.php`](../../../core/tenancy/src/Membership/Internal/Credentials/CredentialCookieQueue.php) 48
- [`Membership/Internal/Credentials/FencedCredentialIssuer.php`](../../../core/tenancy/src/Membership/Internal/Credentials/FencedCredentialIssuer.php) 82
- [`Membership/Internal/Credentials/FinalWriteAdmission.php`](../../../core/tenancy/src/Membership/Internal/Credentials/FinalWriteAdmission.php) 100
- [`Membership/Internal/Expiration/ExpiryScheduler.php`](../../../core/tenancy/src/Membership/Internal/Expiration/ExpiryScheduler.php) 22
- [`Membership/Internal/Inbox/DurableInbox.php`](../../../core/tenancy/src/Membership/Internal/Inbox/DurableInbox.php) 108
- [`Membership/Internal/Persistence/PairStore.php`](../../../core/tenancy/src/Membership/Internal/Persistence/PairStore.php) 308
- [`Membership/Internal/Projection/ReferenceMembershipProjection.php`](../../../core/tenancy/src/Membership/Internal/Projection/ReferenceMembershipProjection.php) 133
- [`Membership/Internal/Refresh/RefreshCoordinator.php`](../../../core/tenancy/src/Membership/Internal/Refresh/RefreshCoordinator.php) 33
- [`Membership/Internal/Switcher/AccountMenu.php`](../../../core/tenancy/src/Membership/Internal/Switcher/AccountMenu.php) 25
- [`Membership/Internal/Switcher/AccountMenuReader.php`](../../../core/tenancy/src/Membership/Internal/Switcher/AccountMenuReader.php) 62
- [`Membership/Internal/Switcher/RedisAccountMenuCache.php`](../../../core/tenancy/src/Membership/Internal/Switcher/RedisAccountMenuCache.php) 168
- [`Membership/Internal/Switcher/StrictAccountsTransport.php`](../../../core/tenancy/src/Membership/Internal/Switcher/StrictAccountsTransport.php) 23
- [`Membership/Internal/Timing/Elapsed.php`](../../../core/tenancy/src/Membership/Internal/Timing/Elapsed.php) 25
- [`Membership/Internal/Transport/AccessTokenValidator.php`](../../../core/tenancy/src/Membership/Internal/Transport/AccessTokenValidator.php) 37
- [`Membership/Internal/Transport/ChannelBinding.php`](../../../core/tenancy/src/Membership/Internal/Transport/ChannelBinding.php) 72
- [`Membership/Internal/Transport/JwsVerifier.php`](../../../core/tenancy/src/Membership/Internal/Transport/JwsVerifier.php) 58
- [`Membership/Internal/Transport/MembershipTrigger.php`](../../../core/tenancy/src/Membership/Internal/Transport/MembershipTrigger.php) 47
- [`Membership/Internal/Transport/StrictJson.php`](../../../core/tenancy/src/Membership/Internal/Transport/StrictJson.php) 139
- [`Membership/Internal/Transport/StrictTransport.php`](../../../core/tenancy/src/Membership/Internal/Transport/StrictTransport.php) 279
- [`Membership/Internal/Transport/TriggerParser.php`](../../../core/tenancy/src/Membership/Internal/Transport/TriggerParser.php) 61
- [`Provisioning/Internal/ClaimAccountSignup.php`](../../../core/tenancy/src/Provisioning/Internal/ClaimAccountSignup.php) 226
- [`Runtime/Internal/TenantCleanupFailure.php`](../../../core/tenancy/src/Runtime/Internal/TenantCleanupFailure.php) 19

**`core/webhooks`**, 91 строк

- [`Internal/WebhookCircuitBreaker.php`](../../../core/webhooks/src/Internal/WebhookCircuitBreaker.php) 91

**`core/wire`**, 37 строк

- [`Server/WireRouteRegistrar.php`](../../../core/wire/src/Server/WireRouteRegistrar.php) 37

**`packages/content`**, 161 строк

- [`Contracts/MediaUsageVerifier.php`](../../../packages/content/src/Contracts/MediaUsageVerifier.php) 15
- [`Schema/ContentSchemaManifest.php`](../../../packages/content/src/Schema/ContentSchemaManifest.php) 146

**`packages/publication`**, 144 строк

- [`Adapters/StudioPoints.php`](../../../packages/publication/src/Adapters/StudioPoints.php) 70
- [`Data/PublicationReceipt.php`](../../../packages/publication/src/Data/PublicationReceipt.php) 10
- [`Events/PublicationChanged.php`](../../../packages/publication/src/Events/PublicationChanged.php) 64

**`packages/site`**, 16 строк

- [`Contracts/SiteChannelValidator.php`](../../../packages/site/src/Contracts/SiteChannelValidator.php) 16
