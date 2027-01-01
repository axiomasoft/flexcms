# Контент и панель

[К списку задач](README.md) · [Модули и зависимости](composition.md)

## 11. Добавить блок с серверным рендерингом

Задача — вывести заголовок и текст в слоте `main`. [TextMedia](../../packages/blocks/blocks/TextMedia/Definition.php) показывает минимальный контракт с необязательным изображением.

1. Создайте заготовку командой `scripts/run-qa.sh exec php artisan flex:make:block notice-card --slot=main --json`. [Генератор](../../packages/content/src/Console/MakeBlockCommand.php) по умолчанию пишет `studio/blocks/NoticeCard/`. Для поставки в модуле укажите `--path=packages/<имя>/blocks` с реальным именем пакета и согласуйте пространство имён класса с PSR-4 пакета.
2. В `Definition::describe()` задайте уникальный `key`, версии `schemaVersion` и `viewContract`, допустимый слот, поля и варианты. Опишите входы шаблона в `publicData`. Укажите файл `views/default.blade.php` и CSS. Для обязательного поля добавьте тест с отсутствующим значением.
3. Подготовьте данные до рендера. Для объектного `viewData` адаптируйте сгенерированный доступ к полям под [шаблон TextMedia](../../packages/blocks/blocks/TextMedia/views/default.blade.php). Выводите значения через экранирующие выражения Blade. Не выполняйте SQL, сетевые вызовы и поиск файлов из шаблона. Пример подключения собственного поставщика данных для `forms.contact` есть в [FormsServiceProvider](../../packages/forms/src/FormsServiceProvider.php).
4. Добавьте класс в `manifest()->components()` по примеру [BlocksModule](../../packages/blocks/src/BlocksModule.php). Если модуль реализует `WithBlocks`, согласуйте ключ и варианты в `blocks()`. [BlockSources](../../packages/render/src/Release/BlockSources.php) выводит корень пакета из файла объявленного компонента. Каталоги `studio/<siteId>/` предназначены для переопределений сайта. Одна заготовка в `studio/blocks` не регистрирует новый пакет.
5. Пересоберите реестры модулей. Затем в тестовой копии соберите блоки с новым идентификатором. [Команда компиляции](../../packages/render/src/Console/CompileBlocksCommand.php) **активирует** созданный выпуск. Проверьте `ok`, `checksum`, ключ блока и темы в JSON.

```sh
scripts/run-qa.sh exec composer blade:check
scripts/run-qa.sh exec php artisan flex:blocks:compile notice-card-1 --json
scripts/run-qa.sh pg tests/Feature/Render/BlockReleaseCommandTest.php tests/Feature/Render/RenderZeroJsZeroScanTest.php
```

Проверьте одинаковые данные в публичной странице и предпросмотре. В публичной версии не должно быть редакторской трассировки, скриптов блока и сканирования каталогов.

## 12. Изменить палитру или добавить тему

1. Для замены акцента измените `--site-accent` в [локальных токенах showcase](../../themes/showcase/tokens.json). В [манифесте showcase](../../themes/showcase/theme.json) родитель — `agency`. Можно унаследовать `--site-paper` и переопределить только отличающиеся цвета.
2. [BuildTokens](../../packages/render/src/Themes/BuildTokens.php) принимает ключи `--site-*` и непрозрачные цвета `#RRGGBB`. После объединения должны присутствовать `--site-ink`, `--site-paper` и `--site-accent`. Допускается один уровень наследования.
3. Для третьей темы добавьте каталог с `theme.json` и `tokens.json`, включите имя в [настройки рендера](../../packages/render/config/flex-render.php) и добавьте каталог в список [сборщика токенов](../../tools/release/build-theme-tokens.php). Сейчас скрипт обрабатывает `agency` и `showcase`.
4. Обновите сгенерированные манифесты и проверьте diff. Для изменения шаблона добавьте [описание переопределения](../../examples/studio-pickup-demo/themes/agency/blocks/studio.pickup-points/override.json), сопоставьте исходный хеш и версию контракта, проверьте [выбор варианта](../../tests/Unit/Render/ResolveVariantTest.php).

```sh
scripts/run-qa.sh exec php tools/release/build-theme-tokens.php --source-root=. --write
scripts/run-qa.sh exec composer theme:check
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Render/BuildTokensTest.php tests/Unit/Render/CheckOverrideTest.php
```

Соберите новый выпуск блоков. Для отката сохраните прежние исходники, реестр, скомпилированные представления и ресурсы вместе. [BlockReleases](../../packages/render/src/Release/BlockReleases.php) умеет проверять и ранее сохранённые выпуски.

## 13. Создать blueprint коллекции

1. Создайте описание статьи. Пример пишет `studio/content-types/article.php`. Повторный запуск без `--force` защищает существующий файл.

```sh
scripts/run-qa.sh exec php artisan flex:make:blueprint article --kind=collection --route='/blog/{slug}' --json
```

2. Проверьте [TypeDefinition](../../packages/content/src/Blueprints/TypeDefinition.php). Согласуйте `typeKey`, пакет, префикс, таблицу и `schemaVersion` с владельцем данных. Назначайте полям постоянные идентификаторы. Уточните требования к созданию, длины и публичные имена через [Field](../../packages/content/src/Blueprints/Field.php).
3. [ContentServiceProvider](../../packages/content/src/ContentServiceProvider.php) загружает файлы через [BlueprintRegistry](../../packages/content/src/Blueprints/BlueprintRegistry.php). Метод `discoverFromDirectory()` исполняет PHP этих файлов, поэтому подключайте только проверенный код. Для внешнего предложения применяйте [проверку AST](../../tests/Feature/Content/BlueprintAstVerifierTest.php).
4. Сгенерируйте DTO и JSON Schema, сравните внешние поля и типы с предыдущей версией. Для статьи проверьте присутствие `StudioArticleData.php` и `studio.article.schema.json` в выводе генератора. Если меняется хранение, добавьте [миграцию](data.md) отдельно. Генератор типов не создаёт таблицы и не публикует маршрут.

```sh
scripts/run-qa.sh exec php artisan flex:content:types --schema-dir=build/content-schemas --json
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Content/BlueprintsAndTypeGenTest.php
```

## 14. Зарегистрировать ресурс Filament

1. Возьмите за основу [FormResource](../../packages/forms/src/Filament/FormResource.php). Задайте модель, `slug`, `azguardKey`, колонки в `table()` и страницы в `getPages()`. Для списка зарегистрируйте `'index' => ListForms::route('/')` по образцу [ListForms](../../packages/forms/src/Filament/Resources/Forms/ListForms.php).
2. Сохраните проверки `AuthorizesResource`, `GatesNavigationByFeature` и `ScopesToActiveScope`. При разрешении конфликта `modifyEloquentQuery` повторите выбор реализации из образца. Ограничивайте выборку уже в запросе. Проверьте доступ по прямой ссылке, даже когда пункт меню скрыт.
3. Добавьте ресурс в `PanelContribution` с правильным `moduleId` и `requiredFeature` по примеру [FormsPanelContribution](../../packages/forms/src/Filament/FormsPanelContribution.php). Верните класс из `panelContributions()` модуля и вызовите `PanelContributions::register()` в провайдере. Для изменения данных используйте сервис владельца.
4. После компиляции реестров проверьте появление страницы, отказ для чужого сайта, отзыв доступа в открытой вкладке и конфликт версий при сохранении. Модальные окна и инспекторы Livewire оставляйте за пределами `@island`.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Arch/AzGuardSurfaceTraitArchTest.php
scripts/run-qa.sh pg tests/Feature/Filament/AdminPanelSmokeTest.php tests/Feature/Filament/OptimisticLockBeforeSaveTest.php
```
