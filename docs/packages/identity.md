# Сотрудники, клиенты и токены (Identity)

[Все пакеты](README.md) · [`core/identity`](../../core/identity)

Хранит учётные записи и сессии, связывает сотрудников с административной панелью и управляет токенами агентов. Разрешение на действие определяет [Access](access.md).

## Пример

При продолжении работы от имени сотрудника получите действующего субъекта через [`StaffUserPrincipalLookup`](../../core/identity/src/StaffUserPrincipalLookup.php).

```php
$actor = $lookup->findActiveById($installationId, $principalId);
```

## Типичная ошибка и защита

После блокировки пользователя прежний ID всё ещё может находиться в задании. При `null` остановите работу. Проверяйте установку, тип субъекта и разрешение на действие, не передавайте токены в журналы.

## Стоимость

Поиск заново читает запись сотрудника. Переиспользуйте результат только в пределах проверяемого действия, чтобы не задержать отзыв прав.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/identity`](../../core/identity/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Identity\IdentityServiceProvider`](../../core/identity/src/IdentityServiceProvider.php) |
| Модуль Packman | [`Flex\Identity\IdentityModule`](../../core/identity/src/IdentityModule.php) |
| Префикс модуля | `idn` |
| Фасеты | `WithSchema` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [panels](panels.md) `^2.0` |
| Нужен пакетам | [extensions](extensions.md), [setup](setup.md), [site](site.md) |
| Остальные требования | `axiomasoft/azguard ^2.0`, `axiomasoft/azguard-audit ^2.0`, `axiomasoft/azguard-filament ^2.0`, `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-panels ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `laravel/framework ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Contracts` · [`AdminPanelPluginContributor`](../../core/identity/src/Contracts/AdminPanelPluginContributor.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_30_000100_create_identity_tables.php`](../../core/identity/database/migrations/2026_12_30_000100_create_identity_tables.php) | `users`, `customers` |
| [`2026_12_30_000110_create_sessions.php`](../../core/identity/database/migrations/2026_12_30_000110_create_sessions.php) | `sessions` |
| [`2026_12_30_000120_create_agent_tokens.php`](../../core/identity/database/migrations/2026_12_30_000120_create_agent_tokens.php) | `idn_agent_tokens` |

<details>
<summary>Связанные тесты (29)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Access/AssembledAuthorizationTest.php`](../../tests/Feature/Access/AssembledAuthorizationTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Content/SaveDraftTest.php`](../../tests/Feature/Content/SaveDraftTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledModularBoxTest.php`](../../tests/Feature/Core/AssembledModularBoxTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Core/IdentityTenancyOrderTest.php`](../../tests/Feature/Core/IdentityTenancyOrderTest.php)
- [`tests/Feature/Extensions/AssembledExtensionWorkerTest.php`](../../tests/Feature/Extensions/AssembledExtensionWorkerTest.php)
- [`tests/Feature/Filament/AdminKitMakeCommandsTest.php`](../../tests/Feature/Filament/AdminKitMakeCommandsTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AzGuardPluginEnabledTest.php`](../../tests/Feature/Filament/AzGuardPluginEnabledTest.php)
- [`tests/Feature/Filament/RevocationDuringOpenTabTest.php`](../../tests/Feature/Filament/RevocationDuringOpenTabTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Operations/AssembledOperationParityTest.php`](../../tests/Feature/Operations/AssembledOperationParityTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/Render/BlockReleaseCommandTest.php`](../../tests/Feature/Render/BlockReleaseCommandTest.php)
- [`tests/Feature/Setup/ReleaseProfileTest.php`](../../tests/Feature/Setup/ReleaseProfileTest.php)
- [`tests/Feature/Site/SiteRequestContextTest.php`](../../tests/Feature/Site/SiteRequestContextTest.php)
- [`tests/Feature/Site/StaffCustomerIsolationTest.php`](../../tests/Feature/Site/StaffCustomerIsolationTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Tools/AssembledMcpHttpAuthTest.php`](../../tests/Feature/Tools/AssembledMcpHttpAuthTest.php)

</details>

<!-- package-reference:end -->
