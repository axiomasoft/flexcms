# Контент и панель

[К списку задач](README.md) · [Модули и зависимости](composition.md)

## 11. Добавить блок с серверным рендерингом

Задача — вывести заголовок и текст в слоте `main`. [TextMedia](../../packages/blocks/blocks/TextMedia/Definition.php) показывает минимальный контракт с необязательным изображением.

1. Создайте заготовку командой `scripts/run-qa.sh exec php artisan flex:make:block notice-card --slot=main --json`. [Генератор](../../packages/content/src/Console/MakeBlockCommand.php) по умолчанию пишет `studio/blocks/NoticeCard/`. Для префикса используйте строчные латинские буквы, цифры и дефис, начните с буквы. При `--prefix=site_news` генератор теперь вернёт `invalid_block_key` до создания каталога. Для поставки в модуле укажите `--path=packages/<имя>/blocks` с реальным именем пакета и согласуйте пространство имён класса с PSR-4 пакета.
2. Опишите блок в `Definition::describe()`. Поле необязательно, пока вы не вызвали `required()` или `default()`. Для обязательного поля добавьте тест с отсутствующим значением.

```php
return Block::make('studio.price-table')
    ->fields(
        Field::text('heading', max: 120)->required(),
        Field::choice('columns', ['2', '3', '4'])->default('3'),
        Field::image('background'),
    );
```

   Этого достаточно, если шаблон лежит в `views/default.blade.php`, а стили — в `assets/default.css`. Остальное укажите только при отличии. Области страницы задаёт `slots()`, второй шаблон — `variant()`. Данные, которых нет среди полей, перечисляет `data()`, чтение записей — `reads()`, версии договора — `version()`. Полный список есть в [Block](../../packages/render/src/Blocks/Block.php) и [Field](../../packages/render/src/Blocks/Field.php).
3. Подготовьте данные до рендера. Генератор сразу принимает объект `$view`, как [TextMedia](../../packages/blocks/blocks/TextMedia/views/default.blade.php). В прежних заготовках замените `$view['heading']` на `$view->heading`. Для необязательного текста отличайте отсутствие и пустую строку от значения `0`. Не перезаписывайте изменённый шаблон через `--force`. Выводите значения через экранирующие выражения Blade. Не выполняйте SQL, сетевые вызовы и поиск файлов из шаблона. Пример подключения собственного поставщика данных для `forms.contact` есть в [FormsServiceProvider](../../packages/forms/src/FormsServiceProvider.php).
4. Добавьте класс в `manifest()->components()` по примеру [BlocksModule](../../packages/blocks/src/BlocksModule.php). Если модуль реализует `WithBlocks`, согласуйте ключ и варианты в `blocks()`. [BlockSources](../../packages/render/src/Release/BlockSources.php) выводит корень пакета из файла объявленного компонента. Каталоги `studio/<siteId>/` предназначены для переопределений сайта. Одна заготовка в `studio/blocks` не регистрирует новый пакет.
5. Пересоберите реестры модулей. Затем в тестовой копии соберите блоки с новым идентификатором. [Команда компиляции](../../packages/render/src/Console/CompileBlocksCommand.php) **активирует** созданный выпуск. Проверьте `ok`, `checksum`, ключ блока и темы в JSON.

```sh
scripts/run-qa.sh exec composer blade:check
scripts/run-qa.sh exec php artisan flex:blocks:compile notice-card-1 --json
scripts/run-qa.sh pg tests/Feature/Render/BlockReleaseCommandTest.php tests/Feature/Render/RenderZeroJsZeroScanTest.php
```

Проверьте одинаковые данные в публичной странице и предпросмотре. Для поля `text` проверьте отказ на разметку при записи. Отдельно передайте в шаблон объект с `heading` равным `<x>` и проверьте экранирование по [тесту генератора](../../tests/Feature/Tools/CmsMcpAndCliTest.php). В публичной версии не должно быть редакторской трассировки, скриптов блока и сканирования каталогов.

Для первой пробы без изменения ядра подойдёт уже загружаемый через PSR-4 [демонстрационный модуль](../../examples/studio-pickup-demo/src/PickupModule.php). В одноразовой копии добавьте определение и Blade в каталог блока и укажите класс определения в списке компонентов. Для блока без стилей оставьте пустой список CSS. Файлы примера не входят в издание.

Для проверки без активации выпуска передайте дескриптор модуля в `BlockSources::discover`, затем в `CompileBlocks`. Проверьте собранный реестр через [ValidateDocument](../../tests/Unit/Content/ValidateDocumentTest.php) и [RenderPage в двух режимах](../../tests/Feature/Render/RenderZeroJsZeroScanTest.php). Включите строку `0`, пробелы, отсутствующее поле и недопустимый тип. Вызывайте `mustShow()`, только если автоматического вывода из шаблона недостаточно.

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

### Как добавить проверку поля в редактор

Пройдите один раз путь адреса страницы. [PageResource](../../packages/content/src/Filament/PageResource.php) регистрирует `/{record}/edit`. [EditPageRecord](../../packages/content/src/Filament/Resources/Pages/EditPageRecord.php) монтирует редактор с проверенным ключом и передаёт событие `content-editor-save`. Форма в [Blade](../../packages/content/resources/views/filament/edit-page.blade.php) вызывает `save()` напрямую. Обе отправки сходятся в [EditPage](../../packages/content/src/Filament/EditPage.php), зарегистрированном как `content.edit-page` в ContentServiceProvider.

1. Начните с падающего примера рядом с `test_invalid_slug_preserves_unsaved_fields_and_slot_until_corrected_or_cancelled` в [SeoRevisionIsolationTest](../../tests/Feature/Seo/SeoRevisionIsolationTest.php). Передайте ошибочное значение и вторую правку. Сверьте версию в БД, ввод, адрес ошибки, повтор, исправление и отмену. Вызовите действие также без видимой кнопки, после отзыва права и со старым снимком.
2. Найдите владельца ограничения. [PageMetadataInput](../../packages/content/src/Editing/PageMetadataInput.php) нормализует метаданные патча. Грамматикой slug владеет CmsSegment. Передайте стабильный код, 422 и путь поля в `ContentException::errors`. Для [SavePageDraftOperation](../../packages/content/src/Operations/SavePageDraftOperation.php) проверьте внешний патч отдельно. У него нет вкладок и автоматического разрешения конфликта. Для нового правила проверьте все входы, в том числе создание страницы.
3. [DraftSaveCoordinator](../../packages/content/src/Editing/DraftSaveCoordinator.php) проверяет привязку и право записи, собирает патч и получает результат после общей транзакции. При наличии правок расширений [EditorSlotCoordinator](../../packages/content/src/Editing/EditorSlotCoordinator.php) передаёт запись FormSlotCoordinator. Сначала сохраняется страница, затем атомарные слоты. Без них транзакцию открывает [SaveDraft](../../packages/content/src/SaveDraft.php). Сохраните повторную проверку права внутри транзакции. Обновляйте форму после фиксации.
4. Для известной пары кода и пути добавьте ветвь в `DraftSaveCoordinator::handleFailure`. Сохраните переданный ввод до исправления или явной отмены. Если два поля редактируют одно значение, укажите имя слота в [PageMetadataController::SEO_SLOTS](../../packages/content/src/Editing/PageMetadataController.php). Через него `EditPage` направляет исправление в уже изменённый слот и сбрасывает только связанную ошибку. Укажите в Blade путь из `errors`, свяжите подсказку и поле через `aria-describedby`, `aria-invalid` и `role="alert"`. Фокус уже переходит к первой ошибке в группе. Ключ группы меняется с `saveKey`, чтобы после отмены в DOM не остался введённый текст. Проверьте это в браузере. Для отзыва доступа и устаревшей версии сохраните отдельные ветви. Серверное состояние защищайте `#[Locked]`. Публичный метод Livewire доступен клиенту.
5. Сравните с [Forms](../../packages/forms/src/Operations/SubmitFormOperation.php). Здесь правило поля принадлежит `coerceAndValidateField`, схема задаёт допустимые поля. Проверьте отказ без записи, разрешённую отправку и повтор с тем же ключом. У отправки своя транзакция и побочные эффекты. Координатор черновиков ей не нужен.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Content/PageCreationTest.php
scripts/run-qa.sh pg tests/Feature/Seo/SeoRevisionIsolationTest.php tests/Feature/Filament/OptimisticLockBeforeSaveTest.php tests/Feature/Content/SaveDraftTest.php
scripts/run-qa.sh exec php tools/qa/check-blade-templates.php
tools/bin/ctx tests forms
```

[PageCreation::fromArray](../../packages/content/src/Data/PageCreation.php) использует PageMetadataInput до вычисления хеша повтора. Для пропущенного описания и явного `null` при создании он подставляет пустую строку. Ищите правило конкретного поля в [PageSeoInput](../../packages/content/src/Editing/PageSeoInput.php). Создание и `set_page_metadata` выбирают Metadata. [SavePageSeoOperation](../../packages/content/src/Operations/SavePageSeoOperation.php) выбирает Slot. В обоих случаях указывайте полный путь `seo.<ключ>`. Для поля формы `description` это `seo.description`, а во вкладке `seo` оно называется `metaDescription`. Проверьте оба входа по образцу [test_slot_alias_cannot_bypass_page_text_limits](../../tests/Feature/Seo/SeoRevisionIsolationTest.php). При правке пропущенный ключ сохраняет старое значение. В Slot заголовок и описание можно очистить через явный `null`, в Metadata они должны быть строками. Не удаляйте `'0'` и `false` при фильтрации. Для записи страницы нужно `cms.document.write`, для изменения вкладки также `seo.meta.edit`.

### От кнопки до подтверждённой версии

1. [EditPageRecord](../../packages/content/src/Filament/Resources/Pages/EditPageRecord.php) разрешает адрес через PageResource и закрепляет установку, сайт и UUID в `documentBinding`. Действие шапки отправляет `content-editor-save`. У родительской записи своя проверка `lock_version`. Версией черновика она не управляет.
2. [EditPage](../../packages/content/src/Filament/EditPage.php) получает отдельный запрос. При гидратации [EditorSessionController](../../packages/content/src/Editing/EditorSessionController.php) проверяет контекст, пользователя, локаль и `mountedDocumentId`. Подписанный снимок может быть старым. Для сравнения с исходным состоянием используйте зашифрованный `draftBase`. Значения полей остаются пользовательским вводом.
3. При записи страницы SaveDraft блокирует документ и черновик, проверяет право заново и сравнивает автора, ключ и хеш до CAS. Для одной вкладки без правок страницы DraftSaveCoordinator всё равно блокирует владельца и проверяет право внутри транзакции. Для нового слота укажите регион, право, ожидаемую версию и порядок записи. Если он меняет ту же строку, как SEO, проверьте, какая запись остаётся последней и как доказать повтор всей команды. Для отдельной таблицы прибавлять единицу к версии страницы нельзя.
4. [PageSeoPatch](../../packages/content/src/Editing/PageSeoPatch.php) фиксирует переданные ключи. [SavePageSeo](../../packages/content/src/SavePageSeo.php) сверяет владельца, блокирует строку, проверяет право и объединяет поля с документом. Выпуск блоков ему не нужен. При отсутствии строки можно продолжить запечатанную ревизию. После `discardDraft` сначала восстановите документ штатной командой страницы. Операция SEO не заменяет отметку удаления.
5. Только после возврата из общей транзакции перечитайте документ и заполните слоты из той же версии. После обрыва ответа повторите исходный снимок с тем же ключом. Новое содержимое требует нового намерения после сверки результата. Ошибка версии требует сравнения с текущими данными. `discardUnsaved` перечитывает страницу и закрывает локальное подтверждение, ранее выданный билет предпросмотра живёт до своего срока.

Проверяйте ветви отказа на настоящей БД. Для поля нужны точный адрес ошибки, неизменная версия, сохранённый соседний ввод и положительный пример на границе. Для слота добавьте проверку отката уже записанной страницы, отказ после отзыва, повтор и отсутствие модуля.

```sh
scripts/run-qa.sh pg tests/Feature/Seo/SeoRevisionIsolationTest.php tests/Feature/Content/SaveDraftTest.php
```


У `page-title` ключ метода — `title`, путь ошибки — `seo.title`, ключ слота — `seo / metaTitle`. При совместном сохранении d1 переходит в d3 за две записи в одной транзакции. Повтор из старого снимка проверяет идемпотентность, ещё одно нажатие после ответа проверяет пустое изменение. Для отмены ввода используйте `discardUnsaved()`. Вызов `discardDraft()` удаляет сам черновик.

В тесте подключите `Tests\Support\AssertsQueryBudget` и измерьте запросы через `captureQueryCount` на одинаковых данных и проверьте изменения строки до и после повтора. В браузере повторите ввод, отказ, исправление и перезагрузку с клавиатуры на 1 и 50 страницах. Отдельно запишите запросы списка, размер ответа Livewire, DOM и фокус. Не включайте рендер списка в стоимость записи черновика.


### Подтверждение конфликта

Найдите [confirmConflict](../../packages/content/src/Editing/ConflictResolutionController.php). Контекст получает сервер при каждом действии. При подтверждении сверяется ключ просмотренного решения, затем открывается транзакция. В `commitReviewedPatch` права и привязка проверяются снова после ожидания блокировок. Правку страницы записывает SaveDraft. Выбор текущего варианта с пустым патчем обходится без записи. Правки слотов сохраняются в форме до явного подтверждения пользователем. При добавлении нового вида правки проверьте его влияние на соседние документы, смену права во время ожидания и повтор по тому же ключу.

```sh
scripts/run-qa.sh pg --filter 'conflict|another_change|long_page_title|slot_alias|external_seo_errors' tests/Feature/Seo/SeoRevisionIsolationTest.php
```

При редактировании по handle различайте адрес и UUID записи. Дочерний EditPage живёт отдельно от EditPageRecord. Проверяйте mountedDocumentId при восстановлении, а в транзакции передавайте ожидаемый UUID в lockNode. Не заменяйте адрес без проверки однозначности. Для регрессии передайте handle после чтения A другому документу B с той же версией. Пример — test_child_editor_cannot_follow_a_handle_to_another_document_after_mount в [SeoRevisionIsolationTest](../../tests/Feature/Seo/SeoRevisionIsolationTest.php).

### Ссылка на действие в списке

1. Начните с [PageResource::table](../../packages/content/src/Filament/PageResource.php). Для обычного перехода по записи сначала используйте штатную авторизацию Filament. Для изменения данных нужны доменная команда, право на момент исполнения и определённый результат повтора. Не выполняйте запись при GET.
2. Измерьте SQL в прогретом запросе при одной и десятках записей. У Pages включённые AzGuard и Packman связывают edit с update. Если стоимость растёт по числу строк, проверьте возможность вычислить видимость в исходном запросе. Сохраните фильтры view и корреляцию по полному ключу. Для предиката без точной проекции проверяйте canEdit только у возвращённых строк. Не перехватывайте остальные ошибки политики.
3. Проверьте клавиатурный переход и прямой URL при доступном просмотре без изменения, отказ после открытия, совпадающий UUID другого сайта и отсутствие модуля. В редакторе сверяйте привязку заново на каждом действии. После записи проверьте повтор старого снимка и ошибку другого поля. Сравните с [SEO](../packages/seo.md), где слот и форма могут менять одно поле в общей транзакции.
4. Запустите проверки ниже. Для нового модуля добавьте собственные примеры в его тестовый набор. Сопоставьте количество видимых строк, SQL, размер ответа, фокус и число обработчиков после повторного открытия по [протоколу](../performance/results/operations.md).

```sh
tools/bin/ctx impact PageResource
scripts/run-qa.sh pg tests/Feature/Filament/SingleEntryPointScreensTest.php tests/Feature/Seo/SeoRevisionIsolationTest.php
scripts/run-qa.sh exec vendor/bin/phpunit tests/Arch
```
