# Классы 03: `site`, `bootstrapper`, `trust`, `setup`, `system`

> Полная классификация **61 файла** `packages/sites`, **128 файлов** `packages/delivery` и **37 файлов** `installer`. Фаза: [P04](../../phases/P04.md).

## 1. `packages/sites` (61 ф.) → `packages/site` (`FlexCMS\Site\`, ~22 ф.)

### ПЕРЕНОСЯТСЯ / ПЕРЕРАБАТЫВАЮТСЯ В `packages/site`:
| Новый класс (`FlexCMS\Site\`) | Источник в `packages/sites/src/` | Ключевые изменения |
|---|---|---|
| `SiteModule`, `SiteServiceProvider` | `SitesModule`, `SitesServiceProvider` | Регистрация `ModelAssignmentScopeDefinition::make(Site::class)` и `SiteMembership` в `azguard/scopes` |
| `Models/Site`, `Models/SiteGroup`, `Models/SiteBinding` | `SiteScope`, `Internal/StoredSiteDirectory` | Нативные Eloquent-модели над `site_sites`, `site_groups`, `site_bindings` |
| `Models/StaffUser` | `Auth/SiteUser` (переписан!) | `extends Authenticatable implements FilamentUser, AzGuardSubject` (таблица `users`, guard `staff`, `__Host-staff_sid`) |
| `Models/Customer` | Новый | `extends Authenticatable` (таблица `customers`, guard `customer`, `storefront_sid`, `DR-26`) |
| `Scopes/SiteMembership` | Новый | Реализация `AzGuard\Scopes\Contracts\AssignmentScopeMembership` |
| `Http/ResolveSite`, `Http/TrustHostsMiddleware`, `Http/TrustProxiesConfig` | `ResolveSite`, `SiteInput`, `SiteKey` | Longest-Specific-Match через PHP 8.5 `Uri\Rfc3986\Uri`; неизвестный `Host` → `421 misdirected_host` |
| `Contracts/{SiteDirectory,SiteChannelValidator}`, `Capabilities/SiteCapabilities` | Без изменений концепции | Очистка от `CoreX\Context` |
| `Data/{SiteRef,BindingMatch}` | `SiteKey` | Иммутабельные DTO |

### УДАЛЯЮТСЯ ИЗ `packages/sites` (35+ файлов legacy IAM / контекст / очередь / установка):
- **Контекст (9):** `Context/{BoxedTenantContext,GuestWorkScope,IndependentControlStore,InstallationMarker,PublicAction,PublicExecution,SiteDataContext,SiteExecution,SitePrincipalAuthority}.php`.
- **Самодельный IAM и `sit_nodes` (9):** `Node.php`, `NodeOperation.php`, `Authorize.php`, `ActionRequest.php`, `Decision.php`, `Fields/SiteFieldPolicy.php`, `Queries/VisibleRecords.php`, `EditorialAccess.php`, `Editors.php`.
- **Очереди `sit_work` (3):** `Queue/{PrepareSiteWork,RunSiteWork,SiteJobPayload}.php`.
- **Установка (9):** `Installation/{CreateFirstAdmin,CreateFirstSite,FirstAdminInput,InstallPrincipal,SiteReceipt,SiteSeed,SitesActivation,UpgradeFirstAdmin,VerifiedInstall}.php`.
- **Настройки и старые UI-обёртки (переходят в `P09`):** `SiteSettingsRepository.php` (→ `core/core` `sys_settings`), `Admin/{AdminPanelPluginRegistry,CmsFilamentSurfaceGate,EditorsPage,SiteSettingsPage,SitesFilamentPlugin}.php`, `Auth/SiteUserProvider.php`, `Contracts/{ProfileRuntimeContext,PublicFormSubmissionGate,PageConsumers}.php`, `Internal/StoredPageConsumers.php`, `Support/CanonicalJson.php`.

> **Гарантия нулевого разлома билда в `P04`:** пока `P05`–`P10` переводят своих потребителей, минимально необходимые устаревшие фасады `FlexCMS\Sites\*` сохраняются **только** в `app/Compat/LegacySites/` (с пометкой `@deprecated`), не загрязняя чистый `packages/site`. Финально удаляются в `P09`/`P10`.

## 2. `installer/` (37 ф.) → `bootstrapper/` (`FlexCMS\Bootstrapper\`, 0 Laravel/`vendor`)

- **Переносятся:** `StageOne`, `Preflight`, `HttpTransport`, `StagingTree`, `ReleaseLock`, `EmergencySwitch`, `BootstrapException`, `Input` + 14 Stage-1 DTO из `installer/src/Data/`.
- **Инвариант `ARCH-12`:** 0 импортов `Illuminate\*`, `Laravel\*`, `CoreX\*`, `Packman\*`. Использует только PHP 8.5 + `ext-sodium`, инлайня `packages/trust/src/Verify/*`.
- Автоудаление `flex-setup.php`: TTL 30 мин; `flex:doctor` возвращает `FAILURE`, если файл остался в `public/`.

## 3. `packages/delivery/Trust/*` (29 ф.) + 4 клиента `installer/` → `packages/trust` (`FlexCMS\Trust\`)

- **`src/Verify/` (strictly zero-dep, `ARCH-12`):** `CanonicalJson`, `EnvelopeVerifier`, `BlockDataVerifier`, `ReceiptVerifier`, `ReleaseVerifier`, `RotateTrust`, `SequenceGuard`, `TrustException` + Data DTO.
- **`src/Clients/`:** `ActivationClient`, `CatalogClient`, `PrivateState`, `SecretScrubber`, `ApplyReceipt`, `LocalPolicy`, `DeliveryVerifier`.
- **Удаляется:** дубликат `installer/src/ArtifactVerifier.php`.
- **Правило `DR-22`:** оффлайн-проверка Ed25519 по сырым байтам `payloadB64`; 0 HTTP-запросов лицензии на клиентских запросах, 0 runtime kill-switch.

## 4. `packages/delivery/Installation/*` + 4 Stage-2 из `installer/` → `packages/setup` (`FlexCMS\Setup\`)

- **Классы:** `Setup`, `SetupActivationFlow`, `SetupStepRunner`, `SharedConfiguration`, `PlanInstall`, `ProvisionRoute`, `RunInstall`, `RunStep`, `ProbeInstall`, `InstallCommand`, `Contracts/{SetupStepContributor,HomePublisher}`, `Schema/SetupSchemaCommand` (`flex:schema`, обёртка над `CoreX\Schema\SchemaGroupExecutor`).
- **Удаляются** старые обёртки `artisan.php`/`index.php` после перевода на `bootstrapper/`.

## 5. `packages/delivery/{Release,Recovery}/*` (48 ф.) → `packages/system` (`FlexCMS\System\`)

- **`src/Release/` (20 ф.):** `CurrentPointer`, `WriteBarrier`, `WriteBarrierMiddleware`, `DeploymentHealth`, `CheckCompatibility`, `PlanFallback`, `ProbeRelease`, `ReconcileRelease`, `RefreshProcesses`, `ReleaseJournal`, `Contracts/HealthProbeContributor`, `Console/DoctorCommand` (`flex:doctor`).
- **`src/Recovery/` (28 ф.):** `VerifyRestoredSet`, `ReplayRestrictions`, `RotateRestoreEpoch`, `RecoverRoute`, `ReconcileRecovery`, `RecoveryReadiness`, `VerifyOutcomes`, `ApplyRestriction`, `ReadInstallationMarker`, `RestrictionJournal`, `MediaRestrictionJournalAdapter` (→ заменяется вызовом `core/media` `corex:media:replay-tombstones` в [P05](../../phases/P05.md)).
- **`src/Control/`:** `IndependentControlStore` (проверка `pg_control_system()` против `shared/proofs/topology.json`).
