# Разрешения и видимость записей (Authorization)

[Все пакеты](README.md) · [`core/access`](../../core/access)

Применяет правила AzGuard к действию и конкретной записи. Субъект приходит из [Identity](identity.md), область — из [контекста](foundation.md).

## Пример

Перед выдачей загруженной записи проверьте её через [`AccessChecker`](../../core/access/src/Contracts/AccessChecker.php). Если результат отрицательный, прервите выдачу.

```php
$canRead = $checker->canOnRecord($principal, 'read', $record);
```

## Типичная ошибка и защита

Общее разрешение `allowed` на тип сущности ещё оставляет проверку отдельной строки. Ограничивайте выборку до пагинации и подсчёта итогов. Скрытие кнопки не защищает обработчик.

## Стоимость

Проверка каждой строки отдельно может дополнительно обращаться к хранилищу. Для коллекций используйте [ScopeResolver](../../core/access/src/Laravel/ScopeResolver.php) и проверяйте план получившегося SQL.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/access`](../../core/access/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Access\AccessServiceProvider`](../../core/access/src/AccessServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0` |
| Нужен пакетам | [admin-kit](admin-kit.md), [dam](dam.md), [extensions](extensions.md), [identity](identity.md), [operations](operations.md), [setup](setup.md), [tools](tools.md), [bundle](bundle.md), [chat](chat.md), [content](content.md), [forms](forms.md), [media](media.md), [publication](publication.md), [seo](seo.md), [site](site.md) |
| Остальные требования | `axiomasoft/azguard ^2.0`, `axiomasoft/azguard-audit ^2.0`, `axiomasoft/azguard-scopes ^2.0`, `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1.1`, `axiomasoft/tenant ^1.0`, `ext-mbstring *`, `illuminate/auth ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-access.php`](../../core/access/config/flex-access.php), [`flex-access`](../../core/access/src/Config/AccessConfigSection.php) |

### Интерфейсы

- `Contracts` · [`AccessChecker`](../../core/access/src/Contracts/AccessChecker.php), [`AccessDecider`](../../core/access/src/Contracts/AccessDecider.php), [`StaffPrincipal`](../../core/access/src/Contracts/StaffPrincipal.php)
- `Laravel` · [`ScopeResolver`](../../core/access/src/Laravel/ScopeResolver.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (41)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Access/AssembledAuthorizationTest.php`](../../tests/Feature/Access/AssembledAuthorizationTest.php)
- [`tests/Feature/Access/CoreAccessShrinkAndAzGuardTest.php`](../../tests/Feature/Access/CoreAccessShrinkAndAzGuardTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Chat/ChatAuditFixesTest.php`](../../tests/Feature/Chat/ChatAuditFixesTest.php)
- [`tests/Feature/Chat/ChatStandaloneTest.php`](../../tests/Feature/Chat/ChatStandaloneTest.php)
- [`tests/Feature/Content/DraftRoundTripTest.php`](../../tests/Feature/Content/DraftRoundTripTest.php)
- [`tests/Feature/Core/AssembledDistributedTest.php`](../../tests/Feature/Core/AssembledDistributedTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/AssembledWebhookOutboxTest.php`](../../tests/Feature/Core/AssembledWebhookOutboxTest.php)
- [`tests/Feature/Extensions/AssembledExtensionWorkerTest.php`](../../tests/Feature/Extensions/AssembledExtensionWorkerTest.php)
- [`tests/Feature/Forms/FormIdempotencyAndRetentionTest.php`](../../tests/Feature/Forms/FormIdempotencyAndRetentionTest.php)
- [`tests/Feature/Media/MediaFocalCropAndCacheTest.php`](../../tests/Feature/Media/MediaFocalCropAndCacheTest.php)
- [`tests/Feature/Media/MediaIsolationAndRevokeTest.php`](../../tests/Feature/Media/MediaIsolationAndRevokeTest.php)
- [`tests/Feature/Media/MediaPublicStaticContractTest.php`](../../tests/Feature/Media/MediaPublicStaticContractTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/OperationParityTest.php`](../../tests/Feature/OperationParityTest.php)
- [`tests/Feature/Operations/AssembledOperationParityTest.php`](../../tests/Feature/Operations/AssembledOperationParityTest.php)
- [`tests/Feature/Operations/LocalFastReadDefaultDenyTest.php`](../../tests/Feature/Operations/LocalFastReadDefaultDenyTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Publication/ChannelParityTest.php`](../../tests/Feature/Publication/ChannelParityTest.php)
- [`tests/Feature/Publication/DynamicPageCacheTest.php`](../../tests/Feature/Publication/DynamicPageCacheTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Feature/Tools/McpAiSecurityTest.php`](../../tests/Feature/Tools/McpAiSecurityTest.php)
- [`tests/Unit/Chat/SiteChatContextTest.php`](../../tests/Unit/Chat/SiteChatContextTest.php)
- [`tests/Unit/Content/MediaPickerControllerTest.php`](../../tests/Unit/Content/MediaPickerControllerTest.php)
- [`tests/Unit/Content/SavePageDraftOperationTest.php`](../../tests/Unit/Content/SavePageDraftOperationTest.php)
- [`tests/Unit/Content/ValidateDocumentTest.php`](../../tests/Unit/Content/ValidateDocumentTest.php)
- [`tests/Unit/Core/Access/AccessConfigurationTest.php`](../../tests/Unit/Core/Access/AccessConfigurationTest.php)
- [`tests/Unit/Core/Operations/ApiDiscoveryTest.php`](../../tests/Unit/Core/Operations/ApiDiscoveryTest.php)
- [`tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php`](../../tests/Unit/Core/Operations/JsonCanonicalAndIdempotencyTest.php)
- [`tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php`](../../tests/Unit/Core/Operations/OperationBusReflectionCacheTest.php)
- [`tests/Unit/Core/Operations/OperationBusTest.php`](../../tests/Unit/Core/Operations/OperationBusTest.php)
- [`tests/Unit/Media/MediaSecurityUploadTest.php`](../../tests/Unit/Media/MediaSecurityUploadTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)

</details>

<!-- package-reference:end -->
