# Состояние установки и восстановление (System)

[Все пакеты](README.md) · [`core/system`](../../core/system)

Координирует выпуск кода, ограничения записи и восстановление установки. Миграция подключения `control` вызывает [ScopeControlSchema](../../core/foundation/src/Context/Laravel/ScopeControlSchema.php) для создания таблиц управления, включая `scp_routes` и `scp_tickets`. Публичный выпуск редакторского контента относится к [Publication](publication.md).

## Пример

Проверьте доступность записи через [`WriteBarrier`](../../core/system/src/Release/WriteBarrier.php) на границе операции. Сохраните штатный учёт уже выполняющихся запросов.

```php
$barrier->assertWritable();
```

## Типичная ошибка и защита

Однократная проверка не гарантирует завершения ранее начатых операций. Перед переключением дождитесь остановки записей. Снимайте барьер только с подтверждённой готовностью из [регламента восстановления](../operations/RECOVERY-AND-RELEASE.md).

## Стоимость

Длительность паузы зависит от незавершённых запросов и проверок готовности. В `flex:doctor --json` проверьте активный барьер, оставшийся установщик и доступность подключённых функций.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/system`](../../core/system/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\System\SystemServiceProvider`](../../core/system/src/SystemServiceProvider.php) |
| Модуль Packman | [`Flex\System\SystemModule`](../../core/system/src/SystemModule.php) |
| Префикс модуля | `sys` |
| Фасеты | `WithPanelContributions`, `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [panels](panels.md) `^2.0`, [schema](schema.md) `^2.0`, [setup](setup.md) `^2.0`, [trust](trust.md) `^2.0` |
| Нужен пакетам | [extensions](extensions.md) |
| Остальные требования | `axiomasoft/packman-schema ^0.1`, `php >=8.5 <8.7` |
| Artisan | [`flex:recovery:reconcile`](../../core/system/src/Recovery/Console/ReconcileRecoveryCommand.php), [`flex:recovery:verify`](../../core/system/src/Recovery/Console/VerifyRecoveryCommand.php), [`flex:doctor`](../../core/system/src/Release/Console/DoctorCommand.php), [`flex:release:reconcile`](../../core/system/src/Release/Console/ReconcileReleaseCommand.php) |

### Интерфейсы

- `Contracts` · [`InstallationMarkerReader`](../../core/system/src/Contracts/InstallationMarkerReader.php)
- `Release` · [`HealthProbeContributor`](../../core/system/src/Release/Contracts/HealthProbeContributor.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`control/2026_12_15_000010_install_scp_control.php`](../../core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php) | — |
| [`tenant/2026_12_15_000030_create_sys_tables.php`](../../core/system/database/migrations/tenant/2026_12_15_000030_create_sys_tables.php) | `sys_installations`, `sys_restrictions` |

<details>
<summary>Связанные тесты (20)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Acceptance/Journey/StageOneInstallAndEditionsTest.php`](../../tests/Acceptance/Journey/StageOneInstallAndEditionsTest.php)
- [`tests/Acceptance/Recovery/MissingIntentPhaseTest.php`](../../tests/Acceptance/Recovery/MissingIntentPhaseTest.php)
- [`tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php`](../../tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php)
- [`tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php`](../../tests/Acceptance/Recovery/RollbackCodeRecoveryTest.php)
- [`tests/Acceptance/Recovery/StaleEpochAndWalGapTest.php`](../../tests/Acceptance/Recovery/StaleEpochAndWalGapTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Setup/SetupStepIdempotencyTest.php`](../../tests/Feature/Setup/SetupStepIdempotencyTest.php)
- [`tests/Feature/System/AssembledRecoveryOwnersTest.php`](../../tests/Feature/System/AssembledRecoveryOwnersTest.php)
- [`tests/Feature/System/IndependentControlClusterTest.php`](../../tests/Feature/System/IndependentControlClusterTest.php)
- [`tests/Feature/System/LeftoverSetupDoctorTest.php`](../../tests/Feature/System/LeftoverSetupDoctorTest.php)
- [`tests/Feature/System/RecoveryAndReleaseCliTest.php`](../../tests/Feature/System/RecoveryAndReleaseCliTest.php)
- [`tests/Feature/Trust/AssembledTrustRootValidityTest.php`](../../tests/Feature/Trust/AssembledTrustRootValidityTest.php)
- [`tests/Unit/Core/Foundation/ModuleInventoryTest.php`](../../tests/Unit/Core/Foundation/ModuleInventoryTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/System/RestrictionJournalHardeningTest.php`](../../tests/Unit/System/RestrictionJournalHardeningTest.php)
- [`tests/Unit/System/WriteBarrierTest.php`](../../tests/Unit/System/WriteBarrierTest.php)

</details>

<!-- package-reference:end -->
