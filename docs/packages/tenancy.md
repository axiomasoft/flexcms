# Арендаторы и рабочие пространства (Tenancy)

[Все пакеты](README.md) · [`core/tenancy`](../../core/tenancy)

Управляет жизненным циклом учётных записей арендаторов, членством, доменами и делегированным входом. Физические ресурсы предоставляет хост через `AccountResources`.

## Пример

Для пути `/w/{slug}` разрешите рабочее пространство через [`WorkspaceResolver`](../../core/tenancy/src/Workspace/Contracts/WorkspaceResolver.php). Значение `null` выбирает пространство пользователя по умолчанию.

```php
$workspace = $resolver->resolve($slug);
```

## Типичная ошибка и защита

Членство в дочернем пространстве не даёт прав в родительском. Проверяйте членство именно в целевой области. При отказе остановите запрос, не подставляйте другое пространство.

## Стоимость

Отделяйте поиск членства в запросе от подготовки окружения арендатора. Для пакетных миграций учитывайте одновременные соединения и объём работ на каждом кластере.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/tenancy`](../../core/tenancy/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Tenancy\TenancyServiceProvider`](../../core/tenancy/src/TenancyServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-schema ^0.1.1`, `axiomasoft/tenant ^1.0`, `ext-filter *`, `ext-mbstring *`, `ext-openssl *`, `firebase/php-jwt ^7.1`, `laravel/framework ^13.0`, `nesbot/carbon ^3.0`, `php >=8.5 <8.7`, `psr/clock ^1.0`, `psr/log ^3.0`, `symfony/http-foundation ^7.2\|^8.0` |
| Конфигурация | [`flex-tenancy.php`](../../core/tenancy/config/flex-tenancy.php) |
| Файлы Events | [`AccountPurged`](../../core/tenancy/src/Account/Events/AccountPurged.php), [`AccountSuspended`](../../core/tenancy/src/Account/Events/AccountSuspended.php), [`ExportReady`](../../core/tenancy/src/Account/Events/ExportReady.php), [`GraceStarted`](../../core/tenancy/src/Account/Events/GraceStarted.php), [`TrialStarted`](../../core/tenancy/src/Account/Events/TrialStarted.php), [`DomainTrustChanged`](../../core/tenancy/src/DomainTrust/Events/DomainTrustChanged.php), [`UserSynced`](../../core/tenancy/src/Identity/Events/UserSynced.php), [`ImpersonationEnded`](../../core/tenancy/src/Impersonation/Events/ImpersonationEnded.php), [`ImpersonationStarted`](../../core/tenancy/src/Impersonation/Events/ImpersonationStarted.php), [`MembershipGranted`](../../core/tenancy/src/Membership/Events/MembershipGranted.php), [`MembershipRevoked`](../../core/tenancy/src/Membership/Events/MembershipRevoked.php), [`TenantContextEnded`](../../core/tenancy/src/Runtime/Events/TenantContextEnded.php), [`TenantContextInitialized`](../../core/tenancy/src/Runtime/Events/TenantContextInitialized.php) |
| Artisan | [`flex:tenancy:wakeup-root-sweep`](../../core/tenancy/src/Integration/Internal/Wakeup/SweepRootWakeups.php), [`flex:tenancy:reconcile-identities`](../../core/tenancy/src/Laravel/Commands/IdentitiesReconcileCommand.php), [`flex:tenancy:pending-clear`](../../core/tenancy/src/Laravel/Commands/PendingClearCommand.php), [`flex:tenancy:pending-create`](../../core/tenancy/src/Laravel/Commands/PendingCreateCommand.php), [`flex:tenancy:migrate`](../../core/tenancy/src/Laravel/Commands/TenantsMigrateCommand.php) |

### Интерфейсы

- `Account` · [`AccountRead`](../../core/tenancy/src/Account/Contracts/AccountRead.php)
- `Contracts` · [`CentralApiClient`](../../core/tenancy/src/Contracts/CentralApiClient.php), [`DomainChallengeStore`](../../core/tenancy/src/Contracts/DomainChallengeStore.php), [`DomainOwnershipProofVerifier`](../../core/tenancy/src/Contracts/DomainOwnershipProofVerifier.php), [`DomainTrustAuthorizer`](../../core/tenancy/src/Contracts/DomainTrustAuthorizer.php), [`DomainTrustPolicy`](../../core/tenancy/src/Contracts/DomainTrustPolicy.php), [`PrincipalWorkspaceResolver`](../../core/tenancy/src/Contracts/PrincipalWorkspaceResolver.php), [`ProvisioningClaim`](../../core/tenancy/src/Contracts/ProvisioningClaim.php), [`TemplateIntegrityVerifier`](../../core/tenancy/src/Contracts/TemplateIntegrityVerifier.php)
- `Identity` · [`IdentitySyncer`](../../core/tenancy/src/Identity/Contracts/IdentitySyncer.php), [`MembershipProjection`](../../core/tenancy/src/Identity/Contracts/MembershipProjection.php)
- `Impersonation` · [`ImpersonationAuditSink`](../../core/tenancy/src/Impersonation/Contracts/ImpersonationAuditSink.php), [`ImpersonationGrantStore`](../../core/tenancy/src/Impersonation/Contracts/ImpersonationGrantStore.php)
- `Membership` · [`AccountClickAuthorizer`](../../core/tenancy/src/Membership/Contracts/AccountClickAuthorizer.php), [`AccountMenuCache`](../../core/tenancy/src/Membership/Contracts/AccountMenuCache.php), [`AccountsReadTransport`](../../core/tenancy/src/Membership/Contracts/AccountsReadTransport.php)
- `Provisioning` · [`AccountResources`](../../core/tenancy/src/Provisioning/Contracts/AccountResources.php), [`TemplateIntegrityChecks`](../../core/tenancy/src/Provisioning/Contracts/TemplateIntegrityChecks.php)
- `Runtime` · [`AccountIsolationMapper`](../../core/tenancy/src/Runtime/Contracts/AccountIsolationMapper.php), [`TenantBindingAuthority`](../../core/tenancy/src/Runtime/Contracts/TenantBindingAuthority.php)
- `Workspace` · [`WorkspaceResolver`](../../core/tenancy/src/Workspace/Contracts/WorkspaceResolver.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`root/2026_10_01_020010_create_root_clusters.php`](../../core/tenancy/database/migrations/root/2026_10_01_020010_create_root_clusters.php) | `root_clusters` |
| [`root/2026_10_01_020020_create_root_templates.php`](../../core/tenancy/database/migrations/root/2026_10_01_020020_create_root_templates.php) | `root_templates` |
| [`root/2026_10_01_020030_create_root_identities.php`](../../core/tenancy/database/migrations/root/2026_10_01_020030_create_root_identities.php) | `root_identities` |
| [`root/2026_10_01_020040_create_root_accounts.php`](../../core/tenancy/database/migrations/root/2026_10_01_020040_create_root_accounts.php) | `root_accounts` |
| [`root/2026_10_01_020050_create_root_identity_accounts.php`](../../core/tenancy/database/migrations/root/2026_10_01_020050_create_root_identity_accounts.php) | `root_identity_accounts` |
| [`root/2026_10_01_020060_create_root_account_products.php`](../../core/tenancy/database/migrations/root/2026_10_01_020060_create_root_account_products.php) | `root_account_products` |
| [`root/2026_10_01_020070_create_root_domains.php`](../../core/tenancy/database/migrations/root/2026_10_01_020070_create_root_domains.php) | `root_domains` |
| [`root/2026_10_01_020080_create_root_oauth_clients.php`](../../core/tenancy/database/migrations/root/2026_10_01_020080_create_root_oauth_clients.php) | `root_oauth_clients` |
| [`root/2026_10_01_020090_create_root_idp_sessions.php`](../../core/tenancy/database/migrations/root/2026_10_01_020090_create_root_idp_sessions.php) | `root_idp_sessions` |
| [`root/2026_10_01_020100_create_root_oauth_refresh_tokens.php`](../../core/tenancy/database/migrations/root/2026_10_01_020100_create_root_oauth_refresh_tokens.php) | `root_oauth_refresh_tokens` |
| [`root/2026_10_01_020110_create_root_impersonation_grants.php`](../../core/tenancy/database/migrations/root/2026_10_01_020110_create_root_impersonation_grants.php) | `root_impersonation_grants` |
| [`root/2026_10_01_020120_create_root_feature_flags.php`](../../core/tenancy/database/migrations/root/2026_10_01_020120_create_root_feature_flags.php) | `root_feature_flags` |
| [`root/2026_10_01_020130_create_root_usage_snapshots.php`](../../core/tenancy/database/migrations/root/2026_10_01_020130_create_root_usage_snapshots.php) | `root_usage_snapshots` |
| [`root/2026_10_01_020140_create_root_migration_batches.php`](../../core/tenancy/database/migrations/root/2026_10_01_020140_create_root_migration_batches.php) | `root_migration_batches` |
| [`root/2026_10_01_020150_create_root_account_schema_state.php`](../../core/tenancy/database/migrations/root/2026_10_01_020150_create_root_account_schema_state.php) | `root_account_schema_state` |
| [`root/2026_10_01_020160_create_root_account_events.php`](../../core/tenancy/database/migrations/root/2026_10_01_020160_create_root_account_events.php) | `root_account_events` |
| [`root/2026_10_01_020170_create_root_account_exports.php`](../../core/tenancy/database/migrations/root/2026_10_01_020170_create_root_account_exports.php) | `root_account_exports` |
| [`root/2026_10_01_020180_create_root_wakeup_hints.php`](../../core/tenancy/database/migrations/root/2026_10_01_020180_create_root_wakeup_hints.php) | `root_wakeup_hints` |
| [`root/2026_10_01_020190_create_root_wakeup_reconciliation_state.php`](../../core/tenancy/database/migrations/root/2026_10_01_020190_create_root_wakeup_reconciliation_state.php) | `root_wakeup_reconciliation_state` |
| [`root/2026_10_01_020990_add_lookup_indexes.php`](../../core/tenancy/database/migrations/root/2026_10_01_020990_add_lookup_indexes.php) | — |
| [`tenant/2026_10_01_020205_create_tnt_user_profiles.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020205_create_tnt_user_profiles.php) | `tnt_user_profiles` |
| [`tenant/2026_10_01_020210_create_wsp_workspaces.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020210_create_wsp_workspaces.php) | `wsp_workspaces` |
| [`tenant/2026_10_01_020220_create_wsp_workspace_members.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020220_create_wsp_workspace_members.php) | `wsp_workspace_members` |
| [`tenant/2026_10_01_020230_create_wsp_invitations.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020230_create_wsp_invitations.php) | `wsp_invitations` |
| [`tenant/2026_10_01_020250_create_tnt_membership_pairs.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020250_create_tnt_membership_pairs.php) | `tnt_membership_pairs` |
| [`tenant/2026_10_01_020260_create_tnt_membership_inbox.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020260_create_tnt_membership_inbox.php) | `tnt_membership_inbox` |
| [`tenant/2026_10_01_020270_add_sys_departments_membership_fks.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020270_add_sys_departments_membership_fks.php) | — |
| [`tenant/2026_10_01_020280_add_sys_department_user_membership_fks.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020280_add_sys_department_user_membership_fks.php) | — |
| [`tenant/2026_10_01_020995_add_lookup_indexes.php`](../../core/tenancy/database/migrations/tenant/2026_10_01_020995_add_lookup_indexes.php) | — |

<details>
<summary>Связанные тесты (2)</summary>

- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Unit/Core/Tenancy/TenancyConfigurationTest.php`](../../tests/Unit/Core/Tenancy/TenancyConfigurationTest.php)

</details>

<!-- package-reference:end -->
