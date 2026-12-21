# Карта классов и связывание модулей

Названия FlexCMS, Studio и сигнатуры в этом каталоге — проект 0.1. У владельца пакета находится код исполнения, у хоста — выбор реализаций. Имена относительны корню пакета из первой таблицы. Для `src/Editing/ResolveField.php` в Content полное имя будет `FlexCMS\Content\Editing\ResolveField`. Методы в таблицах экземплярные, кроме явно помеченных `static`. В сигнатурах операций `S` означает обязательный первый параметр `SiteScope $scope`, `V` — следующий `Viewer $viewer`. Это сокращения документации. Реализация объявляет типы полностью, в том числе в запросах хранилища и фоновых задачах.

## Владение и загрузка

| Модуль и namespace | Корень и точка входа | Регистрация в Laravel | Состав |
|---|---|---|---|
| CMS Content, `FlexCMS\Content` | `packages/content/src/ContentModule.php` | `src/ContentServiceProvider.php` | `cms_*`, документы, ссылки, формы, превью и `core.text-media` |
| Studio Pickup, `Studio\Pickup` | `packages/studio-pickup/src/PickupModule.php` | `src/PickupServiceProvider.php` | `cst_*`, тип, редакционный источник и `studio.pickup-points` |
| CMS Render, `FlexCMS\Render` | `packages/render/src/RenderModule.php` | `src/RenderServiceProvider.php` | Компилятор, темы и Blade. Собственных таблиц нет |
| CMS Publication, `FlexCMS\Publication` | `packages/publication/src/PublicationModule.php` | `src/PublicationServiceProvider.php` | `pub_*`, подготовка, чтение, переключение и сообщение |
| CMS Media publication, `FlexCMS\MediaPublication` | `packages/media-publication/src/MediaPublicationModule.php` | `src/MediaPublicationServiceProvider.php` | `mga_sources`, `mga_grants`, привязка файла к сайту, удержание и отзыв |

1. Для каждого класса модуля реализовать `Packman\Modules\Contracts\Definition\ModuleDefinition::manifest(): ModuleManifest`. Явная регистрация в `extra.packman.module` доверенного пакета. Для четырёх модулей с данными предусмотреть `tablePrefix(): string`, `schemaSetProviders(): array` и отдельный `src/Internal/SchemaSets.php` с `sets(): array` провайдера `SchemaSetProvider`. Разрешённые имена и порядок наборов взять из [карты хранилищ](../ddl/README.md) и [реестра](../../product-launch/wave1/specs/ownership.md). Существующий ориентир — `corex/packages/media/src/MediaModule.php`. Включение провайдера не должно инициировать миграцию.
2. У каждого ServiceProvider метод `register(): void` связывает контракты и владельцев, регистрирует объявления схем и наборы поставщиков. `boot(): void` подключает заявленные позиции панели, представления и разрешённые маршруты. Регистрацию контролировать по двум загрузкам одного профиля и загрузке второго сайта. Единственный объект на весь процесс допустим для неизменяемого реестра одного выпуска без текущего сайта. Содержимое заявки, метки, загруженные факты и решения по правам живут только в области запроса или задания.
3. Для `blocks/` задать отдельные корни автозагрузки `FlexCMS\Content\Blocks\` и `Studio\Pickup\Blocks\`. Реестр определения указывает полный класс. `themes/agency` и `projects/s1` содержат только явно заявленные ресурсы и переопределения. Если core-пакет меняет свои соглашения регистрации, адаптировать сборку в одном месте, сохранив C5.
4. Хост связывает реализации в `app/Providers/PublicationBindings.php::register(): void`. Content владеет правилами документа. Публикация зависит от открытых контрактов Content. Панель вызывает предпросмотр и публикацию через авторизованные действия хоста, которые получают конкретные классы при вызове. Редактор не инстанцирует Publication из конструктора Content. Маршрут картинки принадлежит хосту, выдача читает разрешение из CMS Media publication и активное поколение через отдельный узкий порт. Ни один пакет не загружает Storefront для регистрации базовой CMS.

## Studio Pickup · T07, T12

[Решения D08A, D08B, D14A](../../product-launch/synthesis/07-16.md). Прикладные операции зависят от C2, владельца редакционного снимка и локальной модели. Студия отвечает за вывод типа и обратную совместимость прежней редакции. У торгового адаптера своя проверка адреса и доступности.

| Файл и метод | Вход через DI | Кто вызывает и что наблюдает |
|---|---|---|
| `src/Types/PickupPointType.php` · `static describe(): TypeDefinition` | Нет, стабильные ID заданы в PHP | Компилятор и форма студии. Совпадает перечень колонок, разрешённых полей и правил валидации |
| `src/Generated/PickupPointFields.php` · `static columns(int $version): array`, `static readable(int $version): array` | Сгенерирован из определения | Модель и адаптер формы различают версии, новое поле не попадает наружу автоматически |
| `src/Internal/PointRows.php` · `select(S, PointSelection, FieldSet): iterable`, `writeIfCurrent(S, PointChange, int $seen): bool` | Соединение владельца, локальная модель Eloquent | Запрос списка и перенос проверяют область. Запись допускается только при той же версии |
| `src/Commands/BackfillDistrict.php` · `handle(S, V, DistrictBatch): BatchResult` | PointRows, справочник района, проверка области | Студийная команда переноса. Курсор продвигается только по подтверждённым партиям |
| `src/Queries/PreparePointSnapshot.php` · `handle(S, V, CollectionKey): RecordSnapshot` | PointRows, правила видимости, сборщик digest | Адаптер публикации получает строки с детерминированным порядком и версиями связанных сущностей |
| `src/Queries/ConfirmPointSnapshot.php` · `handle(S, V, ExpectedSourceDigest): SnapshotCheck` | Тот же сборщик, блокировка области коллекции в транзакции | Перед переключением возвращает `unchanged`, `source_changed` или `denied` |
| `src/Queries/ListPickupPoints.php` · `handle(S, V, PointSelection): PointList` | Проверка действия, снимок из входа, адаптер связанного пункта при наличии | Поставщик блока и локальное чтение. В гостевом режиме без подтверждённой версии отказ |
| `blocks/PickupPoints/Definition.php` · `static describe(): array` | Нет | Компиляция и форма получают версии полей, вид и класс запроса |

Инструмент хоста `tools/schema/CompileType.php::handle(TypeDefinition, SchemaSnapshot): ChangePlan` получает определение, прежний снимок, версию генератора и выбранный префикс. Этот инструмент готовит патч вне сервера. Критический отрицательный тест `DistrictUpgradeTest::ParallelCorrection` должен менять значение после чтения партии, прежде чем студия выполнит условную запись. Публичный ориентир Packman — `packman/packages/schema/src/Contracts/Migration/SchemaMigrator.php::migrateSets`, тест `packman/packages/schema/tests/Feature/SchemaSetsPgTest.php`.

## CMS Content · T09

[Решения D02A–B](../../product-launch/synthesis/01-06.md), [D07A, D11A–B и D12A–B](../../product-launch/synthesis/07-16.md). Владелец данных — Content. Интерфейс панели получает только DTO и разрешённые действия. Запись композиции через экран и через инспектор проходит одним маршрутом.

| Файл и метод | Вход через DI | Потребитель и риск |
|---|---|---|
| `src/Editing/PageDraftMapper.php` · `toForm(S, V, DraftDocument): FormState`, `patch(S, V, FormState, DraftDocument): DraftPatch` | Реестр схем и политика полей | Filament. Потеря неизвестных форме данных, подмена ID или изменение скрытого поля |
| `src/Editing/ResolveField.php` · `handle(string $field, array $layers, callable $accepts): array` | Чистая функция с типовым предикатом | Предпросмотр, сравнение области и выдача. Возвращает наличие, значение, источник, закрепление |
| `src/Documents/ValidateDocument.php` · `handle(S, V, DraftDocument): ValidatedDocument` | Реестр и разрешённые слоты | SaveDraft и подготовка версии. Дублированное размещение останавливает сохранение |
| `src/Documents/CollectReferences.php` · `handle(S, ValidatedDocument): ReferenceSet` | Определения видов ссылок | Транзакция редакции и независимая сверка перед публикацией |
| `src/Internal/DocumentRows.php` · `lockDraft(S, DocumentKey): DraftDocument`, `save(S, DraftDocument, DraftReceipt): void`, `append(S, Revision, ReferenceSet): void`, `read(S, RevisionKey): Revision` | Соединение Content | Запись и загрузка неизменяемых версий. Прямой доступ из Blade запрещён |
| `src/SaveDraft.php` · `handle(S, V, DraftPatch): DraftReceipt` | DocumentRows, ValidateDocument, доступ C2 | Обе точки редактирования. Точный повтор возвращает выданный номер, пока это последнее сохранение |
| `src/SealRevision.php` · `handle(S, V, SealRequest): RevisionKey` | DocumentRows, CollectReferences, ValidateDocument | Подготовка кандидата. Индекс и редакция фиксируются рядом, голова остаётся прежней |
| `src/Preview/IssuePreview.php` · `handle(S, V, DraftVersion): PreviewTicket` | Хранилище сессии, часы, версия сборки | Панель получает короткий одноразовый билет |
| `src/Preview/ResolveSelection.php` · `handle(S, V, PreviewSelection): FieldTarget` | Серверная карта показа и проверка прав | Перевод клика в адрес поля. Устаревший выбор требует повторного просмотра |
| `src/Filament/EditPage.php` · `mount(string $nodeId): void`, `save(): void`, `preview(): void`, `selectField(string $ref): void` | Хостовая привязка, mapper и обработчики | Livewire. Повторять получение области на каждом действии |
| `blocks/TextMedia/Definition.php` · `static describe(): array` | Нет | Реестр полей текста и изображения. Ввод не задаёт путь файла |

Тесты хоста — `DraftRoundTripTest` и корпус P3. Прочитанные ориентиры Packman — `packman/packages/filament/src/PackmanFilamentPlugin.php`, `packman/packages/filament/tests/Feature/FilamentSecurityHooksTest.php` и `BindingEditorTest.php`. Наличие плагина само по себе не подтверждает права на конкретное поле или разделённую секцию.

## CMS Render · T08

[Решения D09, D10 и D13](../../product-launch/synthesis/07-16.md). Авторы темы и проекта отвечают за свои локальные файлы. Render проверяет совместимость поставщиков и публичных шаблонов. Ниже `CompileBlocks` работает на сборке, `ResolveVariant` получает уже разрешённую карту одного сайта.

| Файл и метод | Вход через DI | Кто вызывает и что наблюдает |
|---|---|---|
| `src/CompileBlocks.php` · `handle(ReleaseInputs): BlockRegistry` | Поставщики определений, декларированные корни, проверка имён | Сборка выпуска. Отказ при втором определении и неполной цепочке зависимостей |
| `src/Themes/BuildLayers.php` · `handle(S, ThemeSelection, BlockRegistry): ViewLayers` | Реестр тем и данные выпуска | Порядок проект, тема, один родитель, пакет. Выбор сайта ограничивает все локальные файлы |
| `src/Themes/CheckOverride.php` · `handle(OverrideDescriptor, ViewContract): CompatibilityEntry` | Отпечатки старой и новой основы | Предварительная проверка и журнал несовпадений. Несовместимый слот запрещает новую сборку |
| `src/ResolveVariant.php` · `handle(array $layers, array $allowFallback, int $contract, ?string $requested): array` | Функция поверх переданных слоёв | Рендерер и прогрев. Возвращает слой, путь, вариант и признак применения запасного вида |
| `src/Assets/CollectAssets.php` · `handle(ReleaseAssets, SelectedViews): AssetList` | Карта проверенных ресурсов | Страница и проверка сборки. Одинаковая версия общих стилей встречается один раз |
| `src/RenderPage.php` · `handle(S, PagePresentation, RenderMode): RenderedPage` | Разрешение слоя, Blade, CollectAssets | Публичная выдача и отдельное превью. За пределами preview карта выбора отсутствует |

`PagePresentation` — набор уже разрешённых значений и идентификаторов шаблонов. Конкретный поставщик переводит DTO в значения представления. В шаблон не вводятся контейнер, универсальный загрузчик или модели Eloquent. Проверки `ResolveVariantTest` и P2 должны сохранять вычисленную последовательность файлов для каждого случая. Образец поставки CSS в `themeply/packages/css/package.json`, версия исходника берётся из закреплённого состава.

## CMS Media publication · T10

[Решения D16A–B](../../product-launch/synthesis/07-16.md). Владелец оригинала и конверсии — CoreX Media. Vaulter хранит байты и удержания. У модуля CMS только собственные ссылки и решения об использовании. `MediaPolicy` вызывается из CoreX, поэтому его реализация не должна вызывать обратно `MediaLibrary::read`.

| Файл и метод | Вход через DI | Потребитель и риск |
|---|---|---|
| `src/SiteMediaPolicy.php` · `allows(MediaContext, MediaAction, MediaSubject): bool` | Проверенная текущая область C2 и собственные записи источников | CoreX Media. Сигнатура задана SPI, сайт не поступает из MediaContext |
| `src/Internal/UploadAttempt.php` · `run(S, V, ExpectedUpload, Closure): UploadObservation`, `accepts(MediaContext, MediaSubject): bool` | Время жизни одного вызова store, доверенные параметры файла | StoreSource и SiteMediaPolicy. Вернуть MediaFileRef и возможный ID из второго вызова политики. У повтора такого вызова может не быть |
| `src/StoreSource.php` · `handle(S, V, SourceUpload): SourceRef` | MediaLibrary, VaulterDatabase, SiteMediaPolicy | Загрузка из панели. Связать ID с сайтом на том же соединении |
| `src/VerifyDerivative.php` · `handle(ConversionStatus, MediaReadRef, ProfileLimits): DerivativeProof` | Ограниченный буфер, проверка заголовка и декодирования | Подготовка. Проверяются размер, хеш и отсутствие EXIF |
| `src/PrepareGrant.php` · `handle(S, V, ImageUse): PreparedGrant` | MediaLibrary, MediaAttachments, ConversionOperations, BlobStore, BlobPins и VerifyDerivative | Publication получает ID снимка и версию. Без текущей квитанции выпуск запрещён |
| `src/ConfirmGrantUses.php` · `handle(S, V, GrantSelection): ConfirmedUses` | Проверенные источники и разрешения, подключение app действующей транзакции | Publish. Повторно проверить права и неизменность версий, установить первое применение при его отсутствии. Возврат снимка после отзыва не даёт нового допуска |
| `src/Contracts/ActiveGrantUses.php` · `contains(S, GrantRef): bool` | Порт реализует адаптер хоста, запрашивающий подтверждённое поколение | Выдача изображения. Этот вызов читает только манифест без рендера страницы |
| `src/ReadGrantedImage.php` · `handle(S, V, GrantRef): GrantedStream` | ActiveGrantUses, BlobStore, текущие решения об отзыве | HTTP-адаптер хоста. До первого байта разрешение перепроверяется |
| `src/RevokeGrant.php` · `handle(S, V, Revocation): RevocationReceipt` | Журнал запретов оператора и записи владельца | Оператор и восстановление. Отдельно применение к источнику и к одному использованию |
| `src/ReleaseGrantPin.php` · `handle(S, V, RetentionDecision): ReleaseResult` | Подтверждённое отсутствие ссылок, VaulterDatabase и BlobPins | Контролируемая очистка после окна возврата. Только собственный ownerType |

Существующие контракты — `corex/packages/media/src/Files/Contracts/MediaLibrary.php`, `corex/packages/media/src/Conversions/Contracts/ConversionOperations.php`, `vaulter/packages/media/src/Contracts/Cas/BlobPins.php`. Не внедрять внутренние `SqlMediaLibrary` и `BlobPinStore`. Для сверки порядка блокировок и ошибок провести `PinRollback` и `ReplacedConversion` из T10 вместе с `corex/packages/media/tests/Pg/VaulterReferencesTest.php`.

## CMS Publication · T11–T13

[Решения D07B, D14, D15](../../product-launch/synthesis/07-16.md). Все запросы к сайту входят с подтверждённой областью. Для взаимодействия со Studio Pickup, Storefront и Extensions регистрируются адаптеры хоста. Владелец определения блока не получает прямую запись в `pub_heads`.

| Файл и метод | Вход через DI | Потребитель и риск |
|---|---|---|
| `src/PreparePublication.php` · `handle(S, V, ChangeSet): PublicationCandidate` | Чтение головы и редакций, источники, CompileRoutes, CompareImpact | Выпускающий получает набор входов и хеш. Запрос не меняет активную голову |
| `src/CompareImpact.php` · `handle(S, V, BeforeAfter): ImpactReport` | Обход дерева, сверка индекса, ResolveField | Подтверждение и повторная проверка в Publish. Отдельно ссылки и изменения |
| `src/Routes/CompileRoutes.php` · `handle(S, CandidateNodes, RouteContributions): RouteMap` | Проверенный домен, префиксы, нормализатор | Подготовка и возврат. Отказ при занятости, цикле или расхождении ID |
| `src/Internal/GenerationRows.php` · `head(S): GenerationRef`, `lockHead(S): GenerationRef`, `load(S, GenerationRef): Manifest`, `advance(S, ExpectedHead, Manifest): bool` | Основное соединение | Писатель Publish, остальным доступна только проекция чтения. Транзакция включает и маршруты |
| `src/Publish.php` · `handle(S, V, PublishInput): PublicationReceipt` | GenerationRows, подтверждение снимков, доступ, outbox, аудит | Единственный переход головы. Повтор возвращает квитанцию при том же входе и праве |
| `src/PrepareExtensionFallback.php` · `handle(S, V, FallbackRequest): PublicationCandidate` | Активная карта, право на отключение, разрешения пакета, проверка ограниченного diff | Адаптер DisablePackage получает кандидата только для опубликованных мест. Единственная операция фиксации остаётся Publish, проверяющий основание и границы перехода |
| `src/Queries/ContainsGrant.php` · `handle(S, PublishedGrantKey): bool` | Голова и только список применений выбранного поколения | Корневой адаптер выдачи без запроса самой страницы. При недоступной голове обязательна ошибка подтверждения |
| `src/Events/PublicationChanged.php` · `static contract(string $owner): MessageContract`, `envelope(DataScope, string $messageId, string $correlationId, DateTimeImmutable): MessageEnvelope` | Данные подтверждённого перехода | Состав сообщения и регистрация версии. Передать в Outbox на том же соединении |
| `src/Events/WarmPublishedPage.php` · `handle(S, V, MessageEnvelope): WarmResult` | Проверка области задания и текущего манифеста | Работник учитывает повторы и старые события, без записи в голову |
| `src/Queries/CollectPageReferences.php` · `handle(S, V, VisiblePlacements): RequestPlan` | Фильтр видимости, поставщики типов | План пакетного чтения. Несовместимые аудитории не получают общую группу |
| `src/Queries/ResolvePage.php` · `handle(S, V, PageRequest): PageView` | Карта текущего поколения, RequestPlan, разрешённые поставщики и правила C2 | Локальный PHP, Blade и публичный API. Без внутреннего HTTP |
| `src/Http/V1/PageMapper.php` · `handle(PageView): array` | Только проверенный вид страницы | Транспорт JSON, неизвестный блок и частичные отказы |
| `src/Http/V1/ReadPage.php` · `__invoke(Request): JsonResponse` | Привязка T03, ResolvePage, PageMapper | Разрешённый GET v1. Закрытая обёртка CoreX остаётся отдельной пробой |
| `tests/Support/CoreXPointHandler.php` · `handle(RequestContext, array $input, array $parameters): array` | Проверенный субъект и операция чтения | Тест адаптера для авторизованных вызовов. Не добавлять в открытые маршруты |

Для перехода проверить `corex/packages/core/tests/Pg/OutboxAppendPgTest.php` и `corex/packages/core/tests/Feature/OutboxAppendTest.php`. Для транспорта проверить `corex/packages/operations/tests/Feature/OperationParityTest.php` и `AuthorizationLayersTest.php`. Упавший обработчик обязан восстановить предыдущий контекст. Второй запуск после изменения прав заново проверяет доступ к результату. Для прикладных тестов оставить `PublicationRaceTest`, `ChannelParityTest` и `PublicPageV1Test` раздельно, чтобы можно было локализовать ошибку до вызова страницы.

## Где соединяются модули

Корень приложения подключает эти адаптеры в `app/Providers/PublicationBindings.php`. Прикладное правило остаётся у соответствующего владельца. Имена относительны корню приложения. Для W1 достаточно регистрации экземпляра на запрос в контейнере и явного связывания параметров с владельцем. Допуск передаёт [Sites](../access/README.md).

| Точка соединения хоста | Владелец и метод | Что сравнить на границе |
|---|---|---|
| `app/Publication/ActiveImageUses.php` | Хост реализует `ActiveGrantUses::contains(S, GrantRef): bool` через `ContainsGrant::handle` | На двух запросах между проверками сменить поколение или право. Проверить совпадение ID, версии, профиля и области |
| `app/Http/Controllers/GrantedImageController.php` | Хост вызывает `__invoke(Request, string $grantId, string $version): Response` и передаёт проверенный GrantRef в ReadGrantedImage | Заголовки успешного ответа, ноль байтов картинки при 404, 410 или 503. Внутренние ID blob не выводятся |
| `app/Publication/StudioPoints.php` | Хост адаптирует `prepare(S, V, CollectionKey): RecordSnapshot`, `confirm(S, V, ExpectedSourceDigest): SnapshotCheck` и `read(S, V, PointSelection): PointList` к операциям Studio Pickup | На чтении нельзя взять последнюю изменённую запись вместо опубликованной версии. Подмена через враждебный siteId отвергается |
| `app/Publication/ExtensionDisplay.php` | Хост передаёт `forRender(S, PackageRef, int $grantVersion): RenderDecision` в ReadGrant у Extensions | До первого рендера и при попадании в кэш сверять версию. Повторное включение прежнего digest само не снимает резервный вид |
| `app/Publication/HideExtension.php` | Хост принимает `handle(S, V, FallbackRequest): PublicationReceipt` от DisablePackage | Только пакет, ожидаемая голова и ключ попытки. Путь состоит из PrepareExtensionFallback и Publish. Другой документ или состав уже не пройдёт повторную проверку |

У первого применения до фиксации доступно подтверждение `ConfirmGrantUses`, которое не обращается к активной голове и не вызывает обратное чтение. После commit путь выдачи уже проходит через `ActiveGrantUses`. Так редакционная транзакция не требует предварительной публичной видимости нового файла. Для возврата дополнения к показу действует обычная проверка выпускающего с ограничением входа ранее опубликованными данными. Это отдельное основание от отключения администратором.

## Контроль зависимостей и минимальный состав

В первом выпуске DTO из сигнатур — объекты значений у владельца операции. Класс не требует собственного пакета, провайдера или таблицы. Для единственного вложенного значения достаточно типизированного объекта родителя. Отдельный интерфейс оправдан публичным SPI, реальной заменой в профилях или обратной зависимостью, как у ActiveGrantUses. Отсутствие такого порта проверяется отрицательной пробой загрузки с закрытой выдачей.

| Проверка при сборке | Ожидается | Причина остановки |
|---|---|---|
| Убрать Storefront из карты | CMS собирает список пунктов и выдачу | Компиляция требует класс Commerz |
| Убрать активную тему из корня | Явная ошибка выбора при проверке выпуска | Автоматическое переключение сайта на произвольную установленную тему |
| Убрать поставщика для связанного пункта | Закрытый выбор исполнения | Адрес берётся из редакционного текста |
| Удалить регистрацию сообщения | Отказ транзакции публикации | Голова изменилась без подтверждаемого сообщения |
| Повторить рендер в другой области тем же воркером | Повторный выбор путей и доступа | Повторно использована карта первого сайта |
