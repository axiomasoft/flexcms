# Установка и привязка плана (Setup)

[Все пакеты](README.md) · [`core/setup`](../../core/setup)

Продолжает установку после [автономного загрузчика](../../bootstrapper), проверяет среду и ведёт журнал шагов. Схему исполняет [Schema](schema.md), состояние установки хранит [System](system.md).

## Пример

По проверенному намерению установки получите план через [`PlanInstall`](../../core/setup/src/PlanInstall.php). Понадобятся целевые подключения `control` и `pgsql`.

```php
$plan = $planner->handle($intent);
```

## Типичная ошибка и защита

Повтор запуска с другим профилем или базой может смешать две установки. При расхождении `schema-intent.json`, истории шагов или физической привязки остановитесь и сверяйте исходную конфигурацию. Не передавайте секреты аргументами CLI.

## Стоимость

Планирование и сравнение читают каталоги обоих подключений. При повторном запуске учитывайте и проверку уже выполненных шагов.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/setup`](../../core/setup/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Setup\SetupServiceProvider`](../../core/setup/src/SetupServiceProvider.php) |
| Модуль Packman | [`Flex\Setup\SetupModule`](../../core/setup/src/SetupModule.php) |
| Префикс модуля | `stp` |
| Фасеты | `WithSchema` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [identity](identity.md) `^2.0`, [schema](schema.md) `^2.0`, [trust](trust.md) `^2.0` |
| Нужен пакетам | [system](system.md), [publication](publication.md), [site](site.md) |
| Остальные требования | `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `flexcms/bootstrapper ^2.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flexcms.deployment`](../../core/setup/src/Config/DeploymentSection.php) |
| Artisan | [`flexcms:install-stage1`](../../core/setup/src/InstallCommand.php), [`flex:release:profile`](../../core/setup/src/Release/BuildReleaseProfileCommand.php), [`flex:schema`](../../core/setup/src/Schema/SetupSchemaCommand.php) |

### Интерфейсы

- `Contracts` · [`HomePublisher`](../../core/setup/src/Contracts/HomePublisher.php), [`InstallationStore`](../../core/setup/src/Contracts/InstallationStore.php), [`ProfileRuntimeContext`](../../core/setup/src/Contracts/ProfileRuntimeContext.php), [`SetupStepContributor`](../../core/setup/src/Contracts/SetupStepContributor.php), [`SiteDirectoryPort`](../../core/setup/src/Contracts/SiteDirectoryPort.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_15_000020_create_stp_tables.php`](../../core/setup/database/migrations/2026_12_15_000020_create_stp_tables.php) | `stp_steps` |

<details>
<summary>Связанные тесты (21)</summary>

- [`tests/Feature/Core/AmbientContextIsolationTest.php`](../../tests/Feature/Core/AmbientContextIsolationTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/Setup/FullInstallerTest.php`](../../tests/Feature/Setup/FullInstallerTest.php)
- [`tests/Feature/Setup/HostReleaseCacheIsolationTest.php`](../../tests/Feature/Setup/HostReleaseCacheIsolationTest.php)
- [`tests/Feature/Setup/ReleaseProfileTest.php`](../../tests/Feature/Setup/ReleaseProfileTest.php)
- [`tests/Feature/Site/SiteRequestContextTest.php`](../../tests/Feature/Site/SiteRequestContextTest.php)
- [`tests/Feature/System/RecoveryAndReleaseCliTest.php`](../../tests/Feature/System/RecoveryAndReleaseCliTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Trust/AssembledTrustRootValidityTest.php`](../../tests/Feature/Trust/AssembledTrustRootValidityTest.php)
- [`tests/Unit/Core/SetupSchemaCommandCatalogTest.php`](../../tests/Unit/Core/SetupSchemaCommandCatalogTest.php)
- [`tests/Unit/Core/SetupSchemaCommandTrustRootTest.php`](../../tests/Unit/Core/SetupSchemaCommandTrustRootTest.php)
- [`tests/Unit/Setup/InstallationDataTest.php`](../../tests/Unit/Setup/InstallationDataTest.php)
- [`tests/Unit/Setup/SyncRestoreEpochTest.php`](../../tests/Unit/Setup/SyncRestoreEpochTest.php)
- [`tests/Unit/Setup/VerifiedInstallTest.php`](../../tests/Unit/Setup/VerifiedInstallTest.php)
- [`tests/Unit/System/WriteBarrierTest.php`](../../tests/Unit/System/WriteBarrierTest.php)

</details>

<!-- package-reference:end -->
