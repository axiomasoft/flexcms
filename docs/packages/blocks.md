# Определения блоков и шаблоны (Blocks)

[Все пакеты](README.md) · [`packages/blocks`](../../packages/blocks)

Содержит декларации полей, варианты, Blade-шаблоны и стили стандартных блоков. Документ хранит [Content](content.md), проверку и сборку вариантов выполняет [Render](render.md).

## Пример

Прочитайте [определение заголовка](../../packages/blocks/blocks/Heading/Definition.php) и найдите уровень по умолчанию.

```php
$block = \Flex\Blocks\Heading\Definition::describe();
$level = $block['fields']['level']['default']; // h2
```

## Типичная ошибка и защита

Произвольное имя HTML-тега из редактора опасно. В [шаблоне](../../packages/blocks/blocks/Heading/views/default.blade.php) приняты только предусмотренные уровни и экранированный текст. При изменении полей сверяйте `schemaVersion`, `viewContract` и `publicData`.

## Стоимость

Блок получает подготовленные данные. Запросы в цикле шаблона увеличили бы стоимость каждой страницы. Для нового варианта оцените объём HTML и дополнительных ресурсов.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/blocks`](../../packages/blocks/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Blocks\BlocksServiceProvider`](../../packages/blocks/src/BlocksServiceProvider.php) |
| Модуль Packman | [`Flex\Blocks\BlocksModule`](../../packages/blocks/src/BlocksModule.php) |
| Зависит от | [render](render.md) `self.version` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman-modules ^0.1`, `illuminate/support ^13.0`, `php >=8.5 <8.7` |
| Блоки | [`Breadcrumbs`](../../packages/blocks/blocks/Breadcrumbs/Definition.php), [`CtaBanner`](../../packages/blocks/blocks/CtaBanner/Definition.php), [`Divider`](../../packages/blocks/blocks/Divider/Definition.php), [`FaqAccordion`](../../packages/blocks/blocks/FaqAccordion/Definition.php), [`FeatureGrid`](../../packages/blocks/blocks/FeatureGrid/Definition.php), [`Gallery`](../../packages/blocks/blocks/Gallery/Definition.php), [`Group`](../../packages/blocks/blocks/Group/Definition.php), [`Heading`](../../packages/blocks/blocks/Heading/Definition.php), [`Hero`](../../packages/blocks/blocks/Hero/Definition.php), [`Image`](../../packages/blocks/blocks/Image/Definition.php), [`Link`](../../packages/blocks/blocks/Link/Definition.php), [`RichText`](../../packages/blocks/blocks/RichText/Definition.php), [`Stats`](../../packages/blocks/blocks/Stats/Definition.php), [`Testimonial`](../../packages/blocks/blocks/Testimonial/Definition.php), [`Text`](../../packages/blocks/blocks/Text/Definition.php), [`TextMedia`](../../packages/blocks/blocks/TextMedia/Definition.php) |

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (5)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Blocks/BlocksCatalogTest.php`](../../tests/Feature/Blocks/BlocksCatalogTest.php)
- [`tests/Feature/Render/RenderZeroJsZeroScanTest.php`](../../tests/Feature/Render/RenderZeroJsZeroScanTest.php)
- [`tests/Feature/Render/ResolveVariant15CasesTest.php`](../../tests/Feature/Render/ResolveVariant15CasesTest.php)
- [`tests/Unit/Render/RenderPagePerformanceAndTamperTest.php`](../../tests/Unit/Render/RenderPagePerformanceAndTamperTest.php)

</details>

<!-- package-reference:end -->
