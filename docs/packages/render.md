# Сборка шаблонов и вывод HTML (Rendering)

[Все пакеты](README.md) · [`packages/render`](../../packages/render)

Компилирует реестр блоков и ресурсов, выбирает вариант и слой темы, формирует HTML из `PagePresentation`. Источник ревизий и публичных данных — [Publication](publication.md).

[Компилятор](../../packages/render/src/Compiler/BlockDefinitionCompiler.php) проверяет синтаксис ключа через `acceptsKey()`. Ту же проверку выполняет генератор Content до создания файлов. Допустимы две части из строчных латинских букв, цифр и дефиса с точкой между ними. Уникальность ключа и принадлежность классу пакета проверяются только при сборке.

## Пример

Передайте подготовленное публичное представление в [`RenderPage`](../../packages/render/src/RenderPage.php) с явным режимом.

```php
$rendered = $renderer->handle($site, $presentation, RenderMode::Public);
```

## Типичная ошибка и защита

Служебные сведения предпросмотра нельзя отдавать посетителям. Выбирайте `Preview` только после авторизации и разделяйте кэши. Разрешайте шаблоны из проверенного реестра, исключайте произвольные пути из запроса.

## Стоимость

Компиляцию выполняйте при сборке релиза. Для публичного запроса контролируйте обходы каталогов, число блоков и размер итогового HTML.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/render`](../../packages/render/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Render\RenderServiceProvider`](../../packages/render/src/RenderServiceProvider.php) |
| Модуль Packman | [`Flex\Render\RenderModule`](../../packages/render/src/RenderModule.php) |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | [blocks](blocks.md), [content](content.md), [forms](forms.md), [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `illuminate/support ^13.0`, `illuminate/view ^13.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flex-render.php`](../../packages/render/config/flex-render.php), [`flex-render`](../../packages/render/src/Config/RenderConfigSection.php), [`flex-render.themeply`](../../packages/render/src/Config/ThemeplyConfigSection.php) |
| Artisan | [`flex:blocks:compile`](../../packages/render/src/Console/CompileBlocksCommand.php) |

### Интерфейсы

- `Contracts` · [`BlockDataSource`](../../packages/render/src/Contracts/BlockDataSource.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (28)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/PublicationNoServiceLocationArchTest.php`](../../tests/Arch/PublicationNoServiceLocationArchTest.php)
- [`tests/Feature/Blocks/BlocksCatalogTest.php`](../../tests/Feature/Blocks/BlocksCatalogTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Render/BlockReleaseCommandTest.php`](../../tests/Feature/Render/BlockReleaseCommandTest.php)
- [`tests/Feature/Render/RenderZeroJsZeroScanTest.php`](../../tests/Feature/Render/RenderZeroJsZeroScanTest.php)
- [`tests/Feature/Render/ResolveVariant15CasesTest.php`](../../tests/Feature/Render/ResolveVariant15CasesTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Templates/BladeTemplateIntegrityTest.php`](../../tests/Feature/Templates/BladeTemplateIntegrityTest.php)
- [`tests/Unit/Chat/SiteChatContextTest.php`](../../tests/Unit/Chat/SiteChatContextTest.php)
- [`tests/Unit/Content/SavePageDraftOperationTest.php`](../../tests/Unit/Content/SavePageDraftOperationTest.php)
- [`tests/Unit/Content/ValidateDocumentTest.php`](../../tests/Unit/Content/ValidateDocumentTest.php)
- [`tests/Unit/Core/ConfigurationTest.php`](../../tests/Unit/Core/ConfigurationTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Forms/PresentFormTest.php`](../../tests/Unit/Forms/PresentFormTest.php)
- [`tests/Unit/Publication/EffectiveValuesResolverTest.php`](../../tests/Unit/Publication/EffectiveValuesResolverTest.php)
- [`tests/Unit/Publication/ModernCmsCapabilitiesTest.php`](../../tests/Unit/Publication/ModernCmsCapabilitiesTest.php)
- [`tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php`](../../tests/Unit/Publication/RenderedPageResponseAndCachePolicyTest.php)
- [`tests/Unit/Render/BlockDefinitionTest.php`](../../tests/Unit/Render/BlockDefinitionTest.php)
- [`tests/Unit/Render/BuildTokensTest.php`](../../tests/Unit/Render/BuildTokensTest.php)
- [`tests/Unit/Render/CheckOverrideTest.php`](../../tests/Unit/Render/CheckOverrideTest.php)
- [`tests/Unit/Render/PathGuardTest.php`](../../tests/Unit/Render/PathGuardTest.php)
- [`tests/Unit/Render/RenderDtoTest.php`](../../tests/Unit/Render/RenderDtoTest.php)
- [`tests/Unit/Render/RenderPagePerformanceAndTamperTest.php`](../../tests/Unit/Render/RenderPagePerformanceAndTamperTest.php)
- [`tests/Unit/Render/ResolveVariantTest.php`](../../tests/Unit/Render/ResolveVariantTest.php)
- [`tests/Unit/Render/SafeRichTextRendererTest.php`](../../tests/Unit/Render/SafeRichTextRendererTest.php)
- [`tests/Unit/Render/TemplateGuardTest.php`](../../tests/Unit/Render/TemplateGuardTest.php)

</details>

<!-- package-reference:end -->
