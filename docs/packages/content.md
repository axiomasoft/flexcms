# Черновики, документы и ревизии (Content)

[Все пакеты](README.md) · [`packages/content`](../../packages/content)

Управляет описаниями типов, редактированием и фиксацией неизменяемых ревизий. Какую ревизию увидит посетитель, задаёт [Publication](publication.md).

Генератор [нового блока](../development/content.md) создаёт шаблон для объекта `$view`. Проверяйте его исполнение с обязательными и отсутствующими необязательными полями.

## Изображение в редакторе

Форма сохраняет `fileRef`, альтернативный текст и признак декоративного изображения. Версию подтверждает выпуск. Для выбора и предпросмотра проверьте `media.asset.read` в контексте сотрудника. Открытая вкладка не сохраняет право после его отзыва. Для проверки временного файла и сессии выполните [браузерный сценарий](../performance/editor.md). Различайте отзыв одного размещения и запрет источника целиком.

## Пример

После авторизации редактора получите черновик через [`DocumentRepository`](../../packages/content/src/Contracts/DocumentRepository.php). Для сравнения прочитайте выбранную ревизию того же документа и языка.

```php
$draft = $documents->readDraft($site, $documentKey);
$revision = $documents->read($site, $revisionKey);
```

## Изменить редактор

[Проверка поля и тесты](../development/content.md#как-добавить-проверку-поля-в-редактор) показывают обе кнопки сохранения и отдельную команду API. [Привязка редактора](../../packages/content/src/Editing/EditorSessionController.php) учитывает установку, приложение, tenant, область, эпоху восстановления, пользователя, документ и локаль. При смене контекста откройте страницу заново. Если UUID одной записи одновременно служит handle другой в той же области, используйте однозначный ключ. При совпадении двух записей поиск вернёт отказ.

Для родителя и меню используйте `PageWorkspace::navigationTargets`. Запрос ограничен сайтом и локалью. Заголовок берётся из действующего черновика либо последней проверенной ревизии. Выбор из формы проверяется снова перед записью. Полное содержимое вариантов ещё декодируется, поэтому объём работы растёт с числом страниц.

У [ссылки списка](../development/content.md#ссылка-на-действие-в-списке) и прямого входа разные проверки. В запросах по документу передавайте установку и сайт вместе с UUID. Загруженная модель сохраняет исходную область при повторном запросе. Статический запрос по одному ключу остаётся неоднозначным.

## Типичная ошибка и защита

Последняя сохранённая ревизия может быть ещё не опубликована. Получайте публичную версию через релиз. При редактировании учитывайте отсутствие черновика и конфликт версии, проверяйте право на предпросмотр.

[Порядок сохранения из панели](../development/content.md#от-кнопки-до-подтверждённой-версии) описывает независимые запросы, блокировки и повтор. Чтение владельца и черновика одной локали выполняется одним SQL. Для секций список пропускает отсутствующий перевод, обязательная привязка требует документ.

## Стоимость

Фиксация ревизии добавляет данные и ссылки. Для списка страниц запрашивайте ключи, загружайте полное тело только при открытии или сравнении документов.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/content`](../../packages/content/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Content\ContentServiceProvider`](../../packages/content/src/ContentServiceProvider.php) |
| Модуль Packman | [`Flex\Content\ContentModule`](../../packages/content/src/ContentModule.php) |
| Префикс модуля | `cms` |
| Фасеты | `WithOperations`, `WithPanelContributions`, `WithPermissions`, `WithSchema` |
| Права | `cms.document.read`, `cms.document.write`, `cms.document.preview`, `cms.document.publish`, `cms.document.panel` |
| Зависит от | [access](access.md) `^2.0`, [admin-kit](admin-kit.md) `^2.0`, [dam](dam.md) `^2.0`, [extensions](extensions.md) `^2.0`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [panels](panels.md) `^2.0`, [render](render.md) `self.version`, [schema](schema.md) `^2.0`, [sdk](sdk.md) `^2.0`, [site](site.md) `self.version`, [tools](tools.md) `^2.0` |
| Нужен пакетам | [bundle](bundle.md), [forms](forms.md), [publication](publication.md), [seo](seo.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `livewire/livewire ^4.0`, `php >=8.5 <8.7` |
| Конфигурация | [`content`](../../packages/content/src/Config/PreviewConfigSection.php) |
| Artisan | [`flex:content:types`](../../packages/content/src/Console/ContentTypesGenerateCommand.php), [`flex:blueprint:import-proposal`](../../packages/content/src/Console/ImportBlueprintProposalCommand.php), [`flex:make:block`](../../packages/content/src/Console/MakeBlockCommand.php), [`flex:make:blueprint`](../../packages/content/src/Console/MakeBlueprintCommand.php) |

### Операции

| ID | ExposeRest | ExposeMcp | RequiresPermission |
| --- | --- | --- | --- |
| [`cms.page.create_draft`](../../packages/content/src/Operations/CreatePageDraftOperation.php) | — | да | `cms.document.write` |
| [`cms.page.get`](../../packages/content/src/Operations/GetPageOperation.php) | — | да | `cms.document.read` |
| [`cms.blueprint.list`](../../packages/content/src/Operations/InspectBlueprintsOperation.php) | — | да | `cms.document.read` |
| [`cms.page.list`](../../packages/content/src/Operations/ListPagesOperation.php) | — | да | `cms.document.read` |
| [`cms.page.save_draft`](../../packages/content/src/Operations/SavePageDraftOperation.php) | — | да | `cms.document.write` |
| [`cms.page.save_seo`](../../packages/content/src/Operations/SavePageSeoOperation.php) | — | — | `cms.document.write` |

### Интерфейсы

- `Contracts` · [`BlockPreviewProvider`](../../packages/content/src/Contracts/BlockPreviewProvider.php), [`BlueprintProvider`](../../packages/content/src/Contracts/BlueprintProvider.php), [`DocumentRepository`](../../packages/content/src/Contracts/DocumentRepository.php), [`SaveTransportHook`](../../packages/content/src/Contracts/SaveTransportHook.php)
- `Editing` · [`PrepareImages`](../../packages/content/src/Editing/PrepareImages.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_12_30_000100_create_cms_content_tables.php`](../../packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php) | `cms_blueprints`, `cms_documents`, `cms_document_variants`, `cms_revisions`, `cms_drafts`, `cms_references` |

<details>
<summary>Связанные тесты (60)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Arch/PublicationNoServiceLocationArchTest.php`](../../tests/Arch/PublicationNoServiceLocationArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Content/BlueprintAstVerifierTest.php`](../../tests/Feature/Content/BlueprintAstVerifierTest.php)
- [`tests/Feature/Content/DraftRoundTripTest.php`](../../tests/Feature/Content/DraftRoundTripTest.php)
- [`tests/Feature/Content/ImportBlueprintProposalCommandTest.php`](../../tests/Feature/Content/ImportBlueprintProposalCommandTest.php)
- [`tests/Feature/Content/ReferenceMultisetTest.php`](../../tests/Feature/Content/ReferenceMultisetTest.php)
- [`tests/Feature/Content/SaveDraftTest.php`](../../tests/Feature/Content/SaveDraftTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Filament/GlobalSearchHardeningTest.php`](../../tests/Feature/Filament/GlobalSearchHardeningTest.php)
- [`tests/Feature/Filament/OptimisticLockBeforeSaveTest.php`](../../tests/Feature/Filament/OptimisticLockBeforeSaveTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Filament/WidgetFaultIsolationTest.php`](../../tests/Feature/Filament/WidgetFaultIsolationTest.php)
- [`tests/Feature/OperationParityTest.php`](../../tests/Feature/OperationParityTest.php)
- [`tests/Feature/Operations/AssembledOperationParityTest.php`](../../tests/Feature/Operations/AssembledOperationParityTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Publication/ChannelParityTest.php`](../../tests/Feature/Publication/ChannelParityTest.php)
- [`tests/Feature/Publication/DynamicPageCacheTest.php`](../../tests/Feature/Publication/DynamicPageCacheTest.php)
- [`tests/Feature/Publication/ImpactNoHistoricalLeakTest.php`](../../tests/Feature/Publication/ImpactNoHistoricalLeakTest.php)
- [`tests/Feature/Publication/LostOutboxOriginFreshTest.php`](../../tests/Feature/Publication/LostOutboxOriginFreshTest.php)
- [`tests/Feature/Publication/RedirectDeferredTriggerTest.php`](../../tests/Feature/Publication/RedirectDeferredTriggerTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/PublicationRaceTest.php`](../../tests/Feature/PublicationRaceTest.php)
- [`tests/Feature/PublishReleaseTest.php`](../../tests/Feature/PublishReleaseTest.php)
- [`tests/Feature/Render/BlockReleaseCommandTest.php`](../../tests/Feature/Render/BlockReleaseCommandTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Tools/AssembledMcpHttpAuthTest.php`](../../tests/Feature/Tools/AssembledMcpHttpAuthTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Unit/Content/BlueprintsAndTypeGenTest.php`](../../tests/Unit/Content/BlueprintsAndTypeGenTest.php)
- [`tests/Unit/Content/CmsConfigurationTest.php`](../../tests/Unit/Content/CmsConfigurationTest.php)
- [`tests/Unit/Content/CollectReferencesTest.php`](../../tests/Unit/Content/CollectReferencesTest.php)
- [`tests/Unit/Content/DraftConflictTest.php`](../../tests/Unit/Content/DraftConflictTest.php)
- [`tests/Unit/Content/FieldSchemaValidatorTest.php`](../../tests/Unit/Content/FieldSchemaValidatorTest.php)
- [`tests/Unit/Content/MediaPickerControllerTest.php`](../../tests/Unit/Content/MediaPickerControllerTest.php)
- [`tests/Unit/Content/PageCreationTest.php`](../../tests/Unit/Content/PageCreationTest.php)
- [`tests/Unit/Content/SavePageDraftOperationTest.php`](../../tests/Unit/Content/SavePageDraftOperationTest.php)
- [`tests/Unit/Content/StrictJsonDecoderTest.php`](../../tests/Unit/Content/StrictJsonDecoderTest.php)
- [`tests/Unit/Content/ValidateDocumentTest.php`](../../tests/Unit/Content/ValidateDocumentTest.php)
- [`tests/Unit/Core/EditionManifestTest.php`](../../tests/Unit/Core/EditionManifestTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Publication/CompileRoutesTest.php`](../../tests/Unit/Publication/CompileRoutesTest.php)
- [`tests/Unit/Publication/EffectiveValuesResolverTest.php`](../../tests/Unit/Publication/EffectiveValuesResolverTest.php)
- [`tests/Unit/Publication/ModernCmsCapabilitiesTest.php`](../../tests/Unit/Publication/ModernCmsCapabilitiesTest.php)
- [`tests/Unit/Publication/PublishedPageSearchTest.php`](../../tests/Unit/Publication/PublishedPageSearchTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)
- [`tests/Unit/Publication/ScheduledReleaseHandlerTest.php`](../../tests/Unit/Publication/ScheduledReleaseHandlerTest.php)

</details>

<!-- package-reference:end -->
