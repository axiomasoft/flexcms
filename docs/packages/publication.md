# Атомарный выпуск и маршруты (Publication)

[Все пакеты](README.md) · [`packages/publication`](../../packages/publication)

Закрепляет ревизии, снимки блоков и маршруты в релизе, переключает активный указатель сайта и обрабатывает перенаправления. [Render](render.md) получает уже собранное представление.

## Что одобряет сотрудник

Запрос `cms.release.request_approval` фиксирует текущую голову, точную карту запечатанных ревизий с учётом регистра, тему, сборку, канонический домен, языки, установку, tenant, приложение, тип и ID области, изоляцию, язык и эпоху восстановления. Канал запроса допускает переход из MCP в панель. Сотруднику для решения и исполнения нужно действующее `cms.publication.publish` в той же области. При смене контекста, домена или языков требуется новое решение. Заявки прежнего формата перевыпускают после сверки, исторические хеши сохраняют.

Это одобрение конкретных ревизий. Для картинки допустима только сохранённая квитанция текущего выпуска с действующими файлом и версией. Подстановка новой картинки, ревизии, переопределений текста или маршрутов отклоняется. Для нового размещения нужен обычный выпуск уполномоченным издателем. Исполнение сверяет одобренную строку под блокировкой с фактическим составом выпуска и разрешённой командой. При потере права, истечении срока во время ожидания или отзыве размещения транзакция откатывает расходование одобрения, переключение головы и исходящее событие.

При потере ответа сохраните изначальные `PublishInput`, ключ, номер и хеш выпуска. Низкоуровневый повтор может вернуть квитанцию при действующих правах. `publishChanges` и `rollbackTo` заново собирают вход и могут вернуть конфликт. Повтор исполнения через панель может сообщить об изменившемся составе или уже исполненном решении. Сверьте статус заявки, историю, квитанцию и событие, не подбирайте новый ключ. Задание планировщика собирает запечатанные ревизии на момент исполнения и не является таким одобрением.

## Выпуск с изображением

В `ChangeSet` указывайте только то, что меняется. Тема и сборка блоков берутся из действующего выпуска, а при первом выпуске — из собранного реестра. Канонический домен, языки и язык по умолчанию при обычной публикации берутся из настроек сайта (`site_sites`, `site_bindings`) и попадают в новый неизменяемый выпуск; прежний домен добавляется в `domainAliases` и перенаправляет с кодом 301, пока его привязка активна. Откат восстанавливает домен, языки и язык по умолчанию целевого выпуска, проверяя наличие активной корневой привязки. Сайт без активного канонического домена получит отказ `canonical_domain_missing`, не-корневой `path_prefix` — `canonical_path_prefix_unsupported`, удаление языка с опубликованными страницами — `locale_has_published_pages` со списком страниц.

```php
$changes = new ChangeSet($manager->currentHead($scope)->releaseNo, [$pageId => ['ru' => 3]]);
$receipt = $manager->publishChanges($scope, $staff, $changes, $sessionId, $operationKey);
```

Чтобы снять страницу, передайте её в `withdrawals`. Если просто не упомянуть документ, он останется в выпуске. `ScheduledReleasePlanner` по умолчанию тоже сохраняет настройки сайта на момент исполнения.

Документ можно назвать `handle` или UUID. Выпуск хранит одно имя: то, что уже есть в активном выпуске, иначе `handle`. Два имени одного документа в одном изменении дают `duplicate_document`.

`PublicationManager::publishChanges` может подготовить новые размещения при прямой публикации. При раздельной подготовке передайте квитанции явно. Выпуск с одобрением отклонит новое размещение, пока одобрение фиксирует только ревизию. При откате нужна исходная версия файла.

При неизвестном результате сохраните исходный `PublishInput` и ключ. Проверьте квитанцию под тем же пользователем. Повторная подготовка после изменения head может сформировать другую команду. [Порядок блокировок и переход между версиями](../performance/results/dam.md) обязательны для всех писателей.

## Пример

Разрешите запрос через [`ResolvePage`](../../packages/publication/src/Queries/ResolvePage.php) с контекстом операции. Этот путь сохраняет проверку права чтения и при локальном выполнении.

```php
$result = $resolver->executeOperation($site, $operationContext, $pageRequest);
```

## Переход на типизированный результат рендера

[ReadPublishedPage](../../packages/publication/src/Queries/ReadPublishedPage.php) возвращает [RenderedPageResponse](../../packages/publication/src/Data/RenderedPageResponse.php) через `renderResponse()`. Для уже разрешённой страницы используйте `renderViewResponse($scope, $view)`. Оба метода заменяют ручную сборку объекта и удалённый `RenderedPageResponse::fromArray()`. Фасад `PublicationManager::renderPageResponse()` также возвращает этот объект.

```php
$result = $reader->renderResponse($scope, $viewer, $rawUri, $requestHost);
$status = $result->page()->status;
$html = $result->html;
$etag = $result->headers['ETag'] ?? null;
```

Статус, код, адрес перенаправления и сведения о выпуске читайте через `page()`. Итоговые заголовки берите из `$result->headers`. Результат `page()` содержит внутренние данные рендера, включая реестр блоков. Для массивов используйте `toArray()`. Методы `handle()` и `renderView()` сохраняют прежний набор ключей для документа, перенаправления, ошибки и маршрута другого модуля. Публичный JSON по-прежнему формирует [ReadPage](../../packages/publication/src/Http/V1/ReadPage.php).

В HTTP-контроллере передавайте в `respond()` пятым аргументом значение `If-None-Match` или `null` вместо callback. Так рендер и сборка ответа проходят в одной сессии, если её требует форма. Вычислять ETag самостоятельно через `ReadPublishedPage::computeEtag()` больше не нужно. Вместо констант `PUBLIC_CACHE_CONTROL` и `PRIVATE_CACHE_CONTROL` используйте [CacheEnvelope::cacheControlHeader()](../../packages/publication/src/Enums/CacheEnvelope.php). Только `ReleaseSnapshot` получает ETag и при совпадении возвращает пустой ответ 304. Для `LiveTagged` и `Interactive` действует `private, no-store` без ETag.

Формат сохранённого `PageView`, ключи кеша и схема базы не меняются.

Начните с [PublishRelease::handle](../../packages/publication/src/PublishRelease.php). Для проверки страницы, затронутой общей секцией, откройте reverifyDocumentsAndImpact. Изменение зависит от обеих карт ревизий. Список affectedPages кандидата сам по себе недостаточен. [Правило и граница транзакции](../decisions/README.md#повторная-проверка-влияния).

## Типичная ошибка и защита

Чтение отдельных «последних» ревизий смешивает версии страницы, меню и секций. Используйте один манифест релиза. При смене указателя проверяйте ожидаемое состояние и разрешение на выпуск. Ответы с личными данными исключайте из общего кэша.

## Стоимость

На исходном сервере проверяется `pub_release_heads`. Сравнивайте число запросов при попадании в кэш и при его наполнении. Отдельно следите за задержкой прогрева и индексации после выпуска.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/publication`](../../packages/publication/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Publication\PublicationServiceProvider`](../../packages/publication/src/PublicationServiceProvider.php) |
| Модуль Packman | [`Flex\Publication\PublicationModule`](../../packages/publication/src/PublicationModule.php) |
| Префикс модуля | `pub` |
| Фасеты | `WithEvents`, `WithOperations`, `WithPanelContributions`, `WithPermissions`, `WithSchema` |
| Права | `cms.publication.publish`, `cms.publication.disable`, `cms.publication.extensions_disable` |
| Публикует | `publication.released.v1` |
| Обработчики | `WarmPublishedPage`, `IndexPublishedPagesConsumer` |
| Зависит от | [access](access.md) `^2.0`, [content](content.md) `self.version`, [extensions](extensions.md) `^2.0`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [media](media.md) `self.version`, [operations](operations.md) `^2.0`, [outbox](outbox.md) `^2.0`, [panels](panels.md) `^2.0`, [render](render.md) `self.version`, [sdk](sdk.md) `^2.0`, [setup](setup.md) `^2.0`, [site](site.md) `self.version`, [tools](tools.md) `^2.0`, [workflow](workflow.md) `^2.0` |
| Нужен пакетам | [bundle](bundle.md), [forms](forms.md), [seo](seo.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `php >=8.5 <8.7` |
| Конфигурация | [`publication`](../../packages/publication/src/Config/PublicationCacheConfigSection.php) |
| Файлы Events | [`IndexPublishedPagesConsumer`](../../packages/publication/src/Events/IndexPublishedPagesConsumer.php), [`PublicationReleased`](../../packages/publication/src/Events/PublicationReleased.php), [`WarmPublishedPage`](../../packages/publication/src/Events/WarmPublishedPage.php) |
| Artisan | [`flex:introspect`](../../packages/publication/src/Console/IntrospectCommand.php), [`flex:mcp:serve`](../../packages/publication/src/Console/McpServeCommand.php), [`flex:theme:audit`](../../packages/publication/src/Console/ThemeAuditCommand.php) |

### Операции

| ID | ExposeRest | ExposeMcp | RequiresPermission |
| --- | --- | --- | --- |
| [`cms.seo.audit`](../../packages/publication/src/Operations/AuditSeoOperation.php) | — | да | `cms.document.read` |
| [`cms.block.catalog`](../../packages/publication/src/Operations/InspectBlockCatalogOperation.php) | — | да | `cms.document.read` |
| [`cms.release.impact`](../../packages/publication/src/Operations/InspectReleaseImpactOperation.php) | — | да | `cms.document.read` |
| [`cms.site.inspect`](../../packages/publication/src/Operations/InspectSiteOperation.php) | — | да | `cms.document.read` |
| [`cms.release.publish`](../../packages/publication/src/Operations/PublishReleaseToolOperation.php) | — | да | `cms.publication.publish` |
| [`cms.release.request_approval`](../../packages/publication/src/Operations/RequestReleaseApprovalOperation.php) | — | да | `cms.document.write` |
| [`cms.release.schedule`](../../packages/publication/src/Operations/ScheduleReleaseOperation.php) | — | да | `cms.publication.publish` |
| [`cms.redirect.upsert`](../../packages/publication/src/Operations/UpsertRedirectOperation.php) | — | да | `cms.document.write` |

### Интерфейсы

- `Contracts` · [`BlockApiProjector`](../../packages/publication/src/Contracts/BlockApiProjector.php), [`BlockSnapshotProvider`](../../packages/publication/src/Contracts/BlockSnapshotProvider.php), [`CatalogRouteAdapter`](../../packages/publication/src/Contracts/CatalogRouteAdapter.php), [`ExtensionGate`](../../packages/publication/src/Contracts/ExtensionGate.php), [`FieldPolicy`](../../packages/publication/src/Contracts/FieldPolicy.php), [`PageCache`](../../packages/publication/src/Contracts/PageCache.php), [`PageCacheClassifier`](../../packages/publication/src/Contracts/PageCacheClassifier.php), [`PublicBlockPresenter`](../../packages/publication/src/Contracts/PublicBlockPresenter.php), [`PublicationGuard`](../../packages/publication/src/Contracts/PublicationGuard.php), [`PublishReleaseObserver`](../../packages/publication/src/Contracts/PublishReleaseObserver.php), [`ReleaseRepository`](../../packages/publication/src/Contracts/ReleaseRepository.php), [`ReservedSubtreeContributor`](../../packages/publication/src/Contracts/ReservedSubtreeContributor.php), [`SitemapUrlContributor`](../../packages/publication/src/Contracts/SitemapUrlContributor.php), [`SnapshotVerifier`](../../packages/publication/src/Contracts/SnapshotVerifier.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_12_30_000200_create_pub_release_tables.php`](../../packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php) | `pub_releases`, `pub_release_heads`, `pub_routes`, `pub_redirects`, `pub_preview_tokens` |

<details>
<summary>Связанные тесты (50)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Arch/PublicationNoServiceLocationArchTest.php`](../../tests/Arch/PublicationNoServiceLocationArchTest.php)
- [`tests/Feature/Access/AssembledAuthorizationEnforcementTest.php`](../../tests/Feature/Access/AssembledAuthorizationEnforcementTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Filament/WidgetFaultIsolationTest.php`](../../tests/Feature/Filament/WidgetFaultIsolationTest.php)
- [`tests/Feature/OperationParityTest.php`](../../tests/Feature/OperationParityTest.php)
- [`tests/Feature/Performance/QueryBudgetTest.php`](../../tests/Feature/Performance/QueryBudgetTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Publication/ChannelParityTest.php`](../../tests/Feature/Publication/ChannelParityTest.php)
- [`tests/Feature/Publication/DynamicPageCacheTest.php`](../../tests/Feature/Publication/DynamicPageCacheTest.php)
- [`tests/Feature/Publication/ImpactNoHistoricalLeakTest.php`](../../tests/Feature/Publication/ImpactNoHistoricalLeakTest.php)
- [`tests/Feature/Publication/LostOutboxOriginFreshTest.php`](../../tests/Feature/Publication/LostOutboxOriginFreshTest.php)
- [`tests/Feature/Publication/RedirectDeferredTriggerTest.php`](../../tests/Feature/Publication/RedirectDeferredTriggerTest.php)
- [`tests/Feature/Publication/RouteKeyBoundAndLocaleTest.php`](../../tests/Feature/Publication/RouteKeyBoundAndLocaleTest.php)
- [`tests/Feature/Publication/ScheduledReleaseFlowTest.php`](../../tests/Feature/Publication/ScheduledReleaseFlowTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/PublicationRaceTest.php`](../../tests/Feature/PublicationRaceTest.php)
- [`tests/Feature/PublishReleaseTest.php`](../../tests/Feature/PublishReleaseTest.php)
- [`tests/Feature/Render/BlockReleaseCommandTest.php`](../../tests/Feature/Render/BlockReleaseCommandTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php`](../../tests/Feature/Tools/AssembledApprovalBatchExecutionTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Unit/Content/CmsConfigurationTest.php`](../../tests/Unit/Content/CmsConfigurationTest.php)
- [`tests/Unit/Content/PageCreationTest.php`](../../tests/Unit/Content/PageCreationTest.php)
- [`tests/Unit/Core/Outbox/StoredEventTest.php`](../../tests/Unit/Core/Outbox/StoredEventTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Forms/PresentFormTest.php`](../../tests/Unit/Forms/PresentFormTest.php)
- [`tests/Unit/Publication/CanonicalJsonTest.php`](../../tests/Unit/Publication/CanonicalJsonTest.php)
- [`tests/Unit/Publication/CompileRoutesTest.php`](../../tests/Unit/Publication/CompileRoutesTest.php)
- [`tests/Unit/Publication/EffectiveValuesResolverTest.php`](../../tests/Unit/Publication/EffectiveValuesResolverTest.php)
- [`tests/Unit/Publication/LaravelPageCacheTest.php`](../../tests/Unit/Publication/LaravelPageCacheTest.php)
- [`tests/Unit/Publication/ManifestMemoTest.php`](../../tests/Unit/Publication/ManifestMemoTest.php)
- [`tests/Unit/Publication/ModernCmsCapabilitiesTest.php`](../../tests/Unit/Publication/ModernCmsCapabilitiesTest.php)
- [`tests/Unit/Publication/PublishedPageSearchTest.php`](../../tests/Unit/Publication/PublishedPageSearchTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)
- [`tests/Unit/Publication/RevisionNormalizationTest.php`](../../tests/Unit/Publication/RevisionNormalizationTest.php)
- [`tests/Unit/Publication/ScheduledReleaseHandlerTest.php`](../../tests/Unit/Publication/ScheduledReleaseHandlerTest.php)
- [`tests/Unit/Publication/SnapshotNormalizerTest.php`](../../tests/Unit/Publication/SnapshotNormalizerTest.php)

</details>

<!-- package-reference:end -->
