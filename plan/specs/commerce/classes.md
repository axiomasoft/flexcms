# Классы, регистрация и границы работы магазина

Карта предназначена для инженера [T04](../../product-launch/wave1/tasks/T04.md), сопровождающего Commerz [T14](../../product-launch/wave1/tasks/T14.md), автора витрины [T15](../../product-launch/wave1/tasks/T15.md) и интеграции [T16](../../product-launch/wave1/tasks/T16.md). Объём — реально вызываемый путь W1, его зависимости и проверки совместимости. Платежи, выдачу, полноценные возвраты и обмены отложили по [D19–20](../../product-launch/synthesis/17-20-25-26.md). Контрольная отмена относится к проверке истории. Отправки покупателям отсутствуют.

В каждой группе указан владелец изменений. Существующие символы сверены со срезом Commerz `949a8bd7e8e5`. Проектные интерфейсы требуют согласования владельца. Адреса тестов и матрица наблюдений приведены [здесь](01-source-map.md). Условия изменения базы — в [реестре объектов](../../product-launch/wave1/specs/ownership.md).

## Новые классы хоста

Корень `packages/storefront/src/`, пространство `FlexStore\Storefront`. Владелец — Store. Каждый указанный путь является будущим файлом. Префикс подкаталога задаёт часть пространства имён. В сигнатурах далее опущены имена аргументов там, где их выбирает реализация. `SiteScope` и `Viewer` импортируются из Sites. Внедрять зависимости через конструктор. Хранить область и пользователя только на время вызова. Тестовые контроллеры не попадают в клиентскую сборку.

### Регистрация, установка, изоляция · T15, D17A и D26A

| Файл и методы | Входящие зависимости и потребитель | Проверка |
|---|---|---|
| `StorefrontModule.php`, `manifest(): ModuleManifest`, `tablePrefix(): string`, `schemaSetProviders(): array` | Обнаружение Packman в Store. Префикс str и один набор схем владельца привязки корзины | P1 и P4. Составить список схем на чистой установке и обновлении |
| `StorefrontServiceProvider.php`, `register(): void`, `boot(): void` | Регистрация адаптеров, шаблонов и обоих наборов маршрутов только в профиле Store. Поставщик конфигурации разрешает config/storefront.php | P1 на обеих сборках. Ни один класс пакета не нужен для старта CMS |
| `Filament/Orders/OrderSurface.php`, `items(): array` | Метаданные страниц заказов получает адаптер AdminSurfaceContribution в корне приложения. Конечный набор регистрирует AdminServiceProvider по [плану загрузки](../modules/boot.md) | Выключенное разрешение скрывает действие и отклоняет прямой вызов |
| `Plugins/StorefrontPlugin.php`, `manifest(): PluginManifest`, `register(PluginRegistrar): void` | Через Packman объявить вклад OrderPlacedConsumer в OutboxConsumer::KIND. Подключить после регистрации возможностей core | T16 проверяет ровно один внешний адресат и отсутствие дублирующей подписки |
| `Installation/SeedDemo.php`, `run(SiteScope, InstallStep): DemoRefs` | API поставки, Transactions, SaleTermsGuard и команды шести пакетов. Вызывается только подтверждённым шагом установки | DemoSeedTest с разрывом после прихода и проверкой того же backend |
| `Commerz/StoreBinding.php`, `resolve(SiteScope): StoreIdentity`, `context(SiteScope, DateTimeImmutable): CommerceContext` | Доверенная конфигурация, подтверждённый результат шага, Channels и Stores. Активность канала проверяется отдельно на новой продаже | Чтение истории переживает выключение текущей витрины. Установка retail на s2 отклонена |
| `Access/CartAccess.php`, `bind(SiteScope, Viewer, CartId): CartGrant`, `assertOwned(SiteScope, Viewer, CartId): CartGrant`, `revoke(SiteScope, Viewer, CartId): void` | Проверка Sites, таблица str_cart_access на том же соединении, смена доступа под исключительной защитой | CartAccessTest обрывает создание перед bind, отзывает доступ, меняет эпоху |
| `Commerz/CheckoutAdapter.php`, `quote(SiteScope, Viewer, QuoteCartInput): OfferResult`, `confirm(SiteScope, Viewer, PlaceOrderInput): PlacementResult` | StoreBinding, CartAccess, Transactions, SaleTermsGuard, ConfirmedCheckout и адаптер политик C8. Вызывают QuoteCart и PlaceOrder | Внешний commit предшествует отдаче ответа. Повтор K1 обходится без нового расчёта |

### Чтение и команды · T15–16, D17B и D18A/B

| Класс | Предложенная точка вызова | DI и различающий тест |
|---|---|---|
| `Contracts/OfferSource.php` и `Queries/ConfiguredOffers.php` | `select(SiteScope, Viewer, OfferSelection): array` | По умолчанию ConfiguredOffers. Возможна замена в выпуске студии. ReversePriceAlignment |
| `Queries/ListOffers.php` | `handle(SiteScope, Viewer, OfferSelection): OfferList` | OfferSource, проверка области и OfferReader. Один вызов для HTML и API на каждую группу C6. OfferParityTest |
| `Commerz/OfferReader.php` | `read(SiteScope, Viewer, OfferSelection): OfferList` | StoreBinding, Sellables, PriceResolver, StockAvailability и общая защита. OneUnavailable проверяет индексацию по SellableRef |
| `Commands/CreateCart.php` | `handle(SiteScope, Viewer, CreateCartInput): CartResult` | Carts::create, CartAccess::bind и OperationReceipts::once. Проверить потерю ответа до появления кнопки |
| `Commands/SetQuantity.php` | `handle(SiteScope, Viewer, SetQuantityInput): CartResult` | CartAccess, ConditionalCartChanges::quantity и once. Задать одно значение дважды с общим ключом |
| `Commands/SelectPickup.php` | `handle(SiteScope, Viewer, SelectPickupInput): CartResult` | StoreBinding, CartAccess, ConditionalCartChanges::pickup и once. TwinPoint |
| `Commands/QuoteCart.php` | `handle(SiteScope, Viewer, QuoteCartInput): OfferResult` | CheckoutAdapter::quote и once. Повтор даёт то же Q1, срок не продлевается |
| `Commands/PlaceOrder.php` | `handle(SiteScope, Viewer, PlaceOrderInput): PlacementResult` | CheckoutAdapter::confirm, единственный once у Sales. LostReply и PastAcceptance |
| `Queries/ReadOrder.php` | `handle(SiteScope, Viewer, OrderInput): OrderResult` | CartAccess, Orders и ConfirmedCheckout. Другой гость не получает данных по известному ID |

Под `Data/` по одному одноимённому файлу на тип. Входы и выходы — неизменяемые объекты, контролируемая сериализация, собственные правила для веб-формы и JSON. Исходные поля HTTP приведены в [J6](../../product-launch/wave1/examples/J6.md).

| Типы в `Data/` | Состав, который проверяет вызывающая сторона |
|---|---|
| `OfferSelection.php`, `OfferList.php`, `OfferItem.php`, `PriceData.php` | ids, items, поля variantId/title/price/available, пара minor и currency. Цена единицы берётся из Pricing |
| `StoreIdentity.php`, `DemoRefs.php`, `CartGrant.php` | Закрытые идентификаторы привязки, фактические ID шага, субъект и поколение доступа. В HTTP эти объекты не возвращаются |
| `CreateCartInput.php`, `SetQuantityInput.php`, `SelectPickupInput.php`, `QuoteCartInput.php` | У всех clientKey. Для существующей корзины cartId и expectedVersion. Для количества variantId и quantity, для пункта pickupRef |
| `PlaceOrderInput.php` | `fromArray(array $body, string $key): self` проверяет пять полей T1 и ключ. Цену формы не использовать для пересчёта |
| `CartResult.php`, `OfferResult.php`, `PlacementResult.php` | Версия корзины, показанное предложение, сохранённый результат принятия. В каждом ответе только разрешённые поля своего контракта |
| `OrderInput.php`, `OrderResult.php` | orderId и разделённые принятые и текущие значения без внутренних закрытых ссылок |

### Веб, панель и событие · T15–16, D25A/B и D26A/B

| Проектный класс | Метод и вызовы | Мера проверки |
|---|---|---|
| `Http/OffersController.php` | `__invoke(Request): JsonResponse` проверяет публичный вход и передаёт OfferSelection в ListOffers | Нет лишнего HTTP при вызове из PHP |
| `Http/CartController.php` | `create`, `quantity`, `pickup`, `quote` принимают Request и возвращают Response. Вызывают одноимённые по смыслу команды | В API собственный ключ из заголовка, в HTML дополнительно CSRF. Привязка только из C2 |
| `Http/OrderController.php` | `place(Request): Response`, `show(Request, string $orderId): Response` используют PlaceOrder и ReadOrder | HTML 303 и API 201 после commit, динамическое чтение без общего кэша |
| `Queries/ListSellerOrders.php` | `handle(SiteScope, Viewer, SellerFilter): SellerPage` через Orders::list | Перед фильтрами и курсором проверено разрешение продавца. SellerOrdersTest |
| `Queries/ReadSellerOrder.php` | `handle(SiteScope, Viewer, OrderInput): SellerOrder` через Orders::find, history и acceptedForOrder | Проверить старый заказ и отдельно отменённый новый |
| `Filament/Orders/OrderListPage.php`, `OrderDetailPage.php` | Прикладные методы `loadPage(SellerFilter): SellerPage` и `loadOrder(OrderInput): SellerOrder` заново разрешают C2 и вызывают запросы продавца | `Data/{SellerFilter,SellerPage,SellerOrder}.php` представляют только разрешённые значения. Отдельно проверять состояние компонента |
| `Events/OrderPlacedConsumer.php` | `key(): string`, `consume(IntegrationEvent): void` используют CurrentDelivery и SignedExchange | Отправляется только v1 поддерживаемого факта и только при действующем разрешении |
| `Events/SignedExchange.php` | `lookup(DeliveryAttempt): ReceiptLookup`, `post(DeliveryAttempt): ReceiverReceipt` | Клиент стенда, часы и ключи направлений. `Data/{DeliveryAttempt,ReceiptLookup,ReceiverReceipt}.php`. Проверить привязку ответа к попытке |

Будущий независимый приёмник расположен от корня проекта в `tests/Support/ReceiptReceiver/`. Его `EventEndpoint.php` вызывает `Inbox::accept(VerifiedEvent): ReceiverReceipt`, `ReceiptEndpoint.php` вызывает `Inbox::find(string $source, string $eventId): ?ReceiverReceipt`. У `Inbox.php` отдельное подключение. `VerifiedEvent.php` и `ReceiverReceipt.php` принадлежат стенду. Между проектами только протокол [подписанного обмена](06-receiver.md).

## Существующие пакеты Commerz

В таблицах приведены реальные пути от `commerz/packages/`, сигнатуры методов на исходной ревизии и номер строки объявления в первом файле. Для самостоятельного класса указаны его методы, включая внутренние точки отладки. Контракт из core может получить реализацию из пакета другой группы. Самостоятельные DTO для команд находятся у соответствующего владельца в соседнем `Data/`, например `sales/src/Carts/Data/SelectDelivery.php` и `core/src/Ports/Stock/Data/CheckAvailability.php`.

`register(Application $app)` регистратора связывает службы Laravel. `register(PluginRegistrar $registrar)` плагина вносит реализации SPI. Записать после загрузки действующие классы и ключи вкладов. Само наличие строки регистрации не гарантирует выбор активного провайдера. Особый контроль для StockReservations, который возвращается через Reservations из Inventory, и PriceResolver, у которого в core предусмотрен резервный SnapshotPriceResolver. Имена методов с Internal нужны для локализации в upstream. Вызывать их из Store запрещено.

### Core · T04, T14 и T16, D18B, D25B

Точки регистрации `core/src/Laravel/Registrars/CommerzCoreRegistrar.php`, `core/src/Laravel/Registrars/CommerzStoresRegistrar.php`, `core/src/Laravel/Registrars/CommerzPortsRegistrar.php`, `core/src/Plugins/CorePlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `core/src/Stores/Contracts/Stores.php` | `core/src/Stores/Internal/DatabaseStores.php` | `create(CreateStore $command): StoreView` (L22)<br>`find(StoreId $id): StoreView` (L31)<br>`update(UpdateStore $command): StoreView` (L25) | SeedDemo и StoreBinding. Привязка не меняет исторический магазин |
| `core/src/Stores/Contracts/Channels.php` | `core/src/Stores/Internal/DatabaseChannels.php` | `create(CreateChannel $command): ChannelView` (L29)<br>`assertActive(ChannelId $id, ?Currency $currency = null): ChannelView` (L54)<br>`find(ChannelId $id): ChannelView` (L42)<br>`archive(ArchiveChannel $command): ChannelView` (L39) | SeedDemo и новое подтверждение. Архивированный канал не мешает чтению прошлого |
| `core/src/Context/CommerceContext.php` | Тот же файл | `for(ChannelId $channel, Currency $currency, string $locale = 'en', ?DateTimeImmutable $at = null): self` (L49)<br>`withAt(DateTimeImmutable $at): self` (L64) | OfferReader и котировка. Один момент на расчёт и гостевой контекст |
| `core/src/Ports/Sellables/Contracts/Sellables.php` | `core/src/Ports/Sellables/Internal/SellableRouter.php` | `resolveMany(array $refs, CommerceContext $context): array` (L36) | OfferReader и CartQuoter. Контроль порядка и отбрасывание скрытых товаров |
| `core/src/Quotes/Contracts/QuotePipeline.php` | `core/src/Quotes/Internal/StagedQuotePipeline.php` | `run(QuoteInput $input): QuoteResult` (L24) | CartQuoter. Пробный расчёт до активации и контроль конфликта якоря |
| `core/src/Quotes/Internal/BaseStage.php` | Тот же файл | `apply(QuoteState $state): QuoteState` (L44) | Исходная цена. Участник конвейера через CorePlugin |
| `core/src/Quotes/Internal/TotalsStage.php` | Тот же файл | `apply(QuoteState $state): QuoteState` (L45) | Сверка итога после расчёта налога и получения |
| `core/src/Operations/Contracts/Transactions.php` | `core/src/Operations/Internal/DatabaseTransactions.php` | `run(callable $work, int $lockTimeoutMs = 3000): mixed` (L27)<br>`inTransaction(): bool` (L29) | Проверка соединения при заполнении и вложенного отката в T14 |
| `core/src/Operations/Contracts/OperationReceipts.php` | `core/src/Operations/Internal/DatabaseOperationReceipts.php` | `once(string $scope, IdempotencyKey $key, string $fingerprint, callable $work, callable $encode, callable $decode): mixed` (L34) | Команды Store и подтверждение Sales. Две конкурирующие операции под ключом |
| `core/src/Operations/Fingerprint.php` | Тот же файл | `of(mixed $payload): string` (L21) | Отдельные структуры для terms, ключа и ввода команды |
| `core/src/Operations/Contracts/CommittedEvents.php` | `core/src/Operations/Internal/ConnectionCommittedEvents.php` | `dispatch(object $event): void` (L17) | Убедиться в отсутствии события отменённого вложенного действия |
| `core/src/Outbox/Contracts/Outbox.php` | `core/src/Outbox/Internal/DatabaseOutbox.php` | `record(IntegrationEvent $event): void` (L21) | Вызов из координатора до commit. Подтвердить общий откат |
| `core/src/Outbox/Data/IntegrationEvent.php` | Тот же файл | `of(string $type, Ref\|string $aggregateRef, array $payload, int $version = 1, ?DateTimeImmutable $occurredAt = null): self` (L57) | Уже созданный eventId переходит в результат размещения |
| `core/src/Outbox/Contracts/OutboxConsumer.php` | Реализация Store | `key(): string` (L24)<br>`consume(IntegrationEvent $event): void` (L26) | Вклад Store. Тест повторной доставки без второго эффекта |
| `core/src/Outbox/Internal/OutboxRelay.php` | Тот же файл | `relay(int $batch): RelayReport` (L43)<br>`backoffSeconds(int $attempts): int` (L102)<br>`fail(ConnectionInterface $connection, string $table, int $id, int $attempts, Throwable $e): void` (L109) | Внутренняя доставка. Проверить захват, задержку и устаревшую попытку |
| `core/src/Operations/Internal/Console/PruneOperationsCommand.php` | Тот же файл | `handle(CommerzOptions $options, TableNames $tables, ConnectionResolverInterface $connections): int` (L24) | Контроль сохранности принятого результата после 30 дней |

### Catalog · T04, T15, D17A/B, D20A

Точки регистрации `catalog/src/Laravel/Registrars/CatalogRegistrar.php`, `catalog/src/Plugins/CatalogPlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `catalog/src/ProductTypes/Contracts/ProductTypes.php` | `catalog/src/ProductTypes/Internal/DatabaseProductTypes.php` | `create(CreateProductType $command): ProductTypeView` (L34) | SeedDemo. Физический товар с обязательным получением |
| `catalog/src/Products/Contracts/Products.php` | `catalog/src/Products/Internal/DatabaseProducts.php` | `create(CreateProduct $command): ProductView` (L43)<br>`update(UpdateProduct $command): ProductView` (L46)<br>`upsertMany(UpsertProducts $command): UpsertProductsResult` (L70) | Наименование строки и обход через пакетное обновление |
| `catalog/src/Variants/Contracts/Variants.php` | `catalog/src/Variants/Internal/DatabaseVariants.php` | `create(CreateVariant $command): VariantView` (L46)<br>`findBySku(string $sku): VariantView` (L75)<br>`upsertMany(UpsertVariants $command): UpsertVariantsResult` (L84) | Привязка к одному UUID. Повтор установки с чужим SKU |
| `catalog/src/Listings/Contracts/Listings.php` | `catalog/src/Listings/Internal/DatabaseListings.php` | `publish(PublishProduct $command): ListingView` (L27)<br>`unpublish(UnpublishProduct $command): ListingView` (L30) | Момент доступности карточки. HiddenByClock |
| `core/src/Ports/Sellables/Contracts/SellableProvider.php` | `catalog/src/Variants/Internal/VariantSellables.php` | `key(): string` (L24)<br>`resolve(array $refs, CommerceContext $context): array` (L32) | Вклад CatalogPlugin. Статус публикации, масса, локализованное имя |
| `catalog/src/Routes/Contracts/UrlRoutes.php` | `catalog/src/Routes/Internal/DatabaseUrlRoutes.php` | `assignCanonical(AssignCanonicalSlug $command): UrlRouteView` (L22)<br>`resolve(ResolveRoute $query): CanonicalRoute\|RedirectRoute` (L25)<br>`findCanonical(ChannelId $channel, string $locale, string $entityType, string $entityId): UrlRouteView` (L28)<br>`forEntity(string $entityType, string $entityId, ?ChannelId $channel = null, ?string $locale = null): array` (L31) | Владелец slug. Коллизия с C4 должна остановить смену поколения |
| `catalog/src/Projection/Contracts/StorefrontProjection.php` | `catalog/src/Projection/Internal/DatabaseStorefrontProjection.php` | `list(ListStorefrontProducts $query): Page` (L36) | Только кандидаты. Изолированная проверка отставшей проекции |
| `catalog/src/Projection/Internal/StorefrontOutboxProjector.php` | Тот же файл | `key(): string` (L34)<br>`consume(IntegrationEvent $event): void` (L39) | Внутренняя проекция через CatalogPlugin. Возможен повтор постороннего события |

### Pricing · T04, T14–15, D17B, D18A

Точки регистрации `pricing/src/Laravel/Registrars/PricingRegistrar.php`, `pricing/src/Plugins/PricingPlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `pricing/src/PriceLists/Contracts/PriceLists.php` | `pricing/src/PriceLists/Internal/DatabasePriceLists.php` | `create(CreatePriceList $command): PriceListView` (L36)<br>`assignChannels(AssignPriceListChannels $command): PriceListView` (L48)<br>`update(UpdatePriceList $command): PriceListView` (L39) | Вставка конкурирующего приоритетного прайса |
| `pricing/src/Prices/Contracts/Prices.php` | `pricing/src/Prices/Internal/DatabasePrices.php` | `set(SetPrice $command): PriceView` (L38)<br>`setMany(SetPrices $command): array` (L49)<br>`remove(RemovePrice $command): void` (L58)<br>`reschedule(ReschedulePrice $command): PriceView` (L56) | Котировка после обычного и пакетного изменения цены |
| `pricing/src/Prices/Contracts/StagedPrices.php` | `pricing/src/Prices/Internal/DatabaseStagedPrices.php` | `publish(PublishStagedPrices $command): array` (L57) | Контроль публикации отложенного изменения под защитой |
| `core/src/Ports/Prices/Contracts/PriceResolver.php` | `pricing/src/Prices/Internal/DatabasePriceResolver.php` | `resolveMany(array $requests, CommerceContext $context): array` (L23) | Витрина и базовый этап котировки. ReversePriceAlignment |
| `pricing/src/Taxes/Contracts/Taxes.php` | `pricing/src/Taxes/Internal/DatabaseTaxes.php` | `defineClass(DefineTaxClass $command): TaxClassView` (L31)<br>`defineZone(DefineTaxZone $command): TaxZoneView` (L37)<br>`setRate(SetTaxRate $command): TaxRateView` (L53)<br>`removeRate(RemoveTaxRate $command): void` (L62) | Одна явная нулевая ставка с обеими базами |
| `pricing/src/Calculation/Contracts/TaxCalculator.php` | `pricing/src/Calculation/Internal/RatesTaxCalculator.php` | `key(): string` (L26)<br>`calculate(TaxRequest $request): TaxResult` (L33) | Вклад PricingPlugin. Контроль зоны при смене адреса |
| `pricing/src/Calculation/Internal/TaxStage.php` | Тот же файл | `apply(QuoteState $state): QuoteState` (L51) | Условие присутствия класса налога тарифа и суммы после скидок |

### Inventory · T04, T14–15, D17A, D18B

Точки регистрации `inventory/src/Laravel/Registrars/InventoryPortsRegistrar.php`, `inventory/src/Plugins/InventoryPlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `inventory/src/Locations/Contracts/Locations.php` | `inventory/src/Locations/Internal/DatabaseLocations.php` | `create(CreateLocation $command): LocationView` (L26)<br>`archive(ArchiveLocation $command): LocationView` (L32) | SeedDemo. Склад доступен каналу |
| `inventory/src/Sources/Contracts/StockSources.php` | `inventory/src/Sources/Internal/DatabaseStockSources.php` | `assign(AssignSource $command): StockSourceView` (L21)<br>`unassign(UnassignSource $command): void` (L23) | Выбор источника для канала и отказ при потере связи |
| `inventory/src/Items/Contracts/StockItems.php` | `inventory/src/Items/Internal/DatabaseStockItems.php` | `create(CreateStockItem $command): StockItemView` (L32)<br>`link(LinkSellable $command): StockLinkView` (L53)<br>`unlink(UnlinkSellable $command): void` (L55) | Уникальная связь варианта со складской единицей |
| `inventory/src/Stock/Contracts/StockLevels.php` | `inventory/src/Stock/Internal/DatabaseStockLevels.php` | `receive(ReceiveStock $command): StockLevelView` (L35)<br>`level(StockItemId $item, LocationId $location): StockLevelView` (L47) | Контроль прихода и разрешённой проверки onHand и reserved |
| `core/src/Ports/Stock/Contracts/StockAvailability.php` | `inventory/src/Availability/Internal/DatabaseAvailability.php` | `check(CheckAvailability $query): AvailabilityAnswer` (L15) | Только показ доступности. Проверить нулевой и отсутствующий остаток |
| `core/src/Ports/Stock/Contracts/StockReservations.php` | `inventory/src/Reservations/Internal/DatabaseReservations.php` | `reserve(ReserveStock $command): ReservationResult` (L28)<br>`release(ReleaseReservation $command): void` (L31) | Координатор размещения и отмена. Проверка последней единицы |
| `inventory/src/Reservations/Contracts/Reservations.php` | `inventory/src/Reservations/Internal/DatabaseReservations.php` | `find(string $demand): ReservationView` (L49) | Просмотр резерва для сверки через API Inventory |
| `inventory/src/Common/Internal/StockLedger.php` | Тот же файл | `lock(array $pairs): array` (L108)<br>`hold(LevelRow $level, int $quantity, bool $backorder): LevelRow` (L229)<br>`unhold(LevelRow $level, int $quantity): LevelRow` (L249) | Внутренняя точка барьера. Уровни берутся в едином порядке |

### Shipping · T04, T14–15, D18A, D19A

Точки регистрации `shipping/src/Laravel/Registrars/ShippingRegistrar.php`, `shipping/src/Plugins/ShippingPlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `shipping/src/Zones/Contracts/Zones.php` | `shipping/src/Zones/Internal/DatabaseZones.php` | `create(CreateZone $command): ZoneView` (L30)<br>`setMembers(SetZoneMembers $command): ZoneView` (L41) | Сопоставление адреса и ограничения тарифа |
| `shipping/src/Methods/Contracts/Methods.php` | `shipping/src/Methods/Internal/DatabaseMethods.php` | `create(CreateMethod $command): MethodView` (L39)<br>`setRates(SetMethodRates $command): MethodView` (L54)<br>`assignChannels(AssignMethodChannels $command): MethodView` (L62)<br>`disable(DisableMethod $command): MethodView` (L71) | Выбор разрешённого канала, смена тарифа после показа |
| `shipping/src/PickupPoints/Contracts/PickupPoints.php` | `shipping/src/PickupPoints/Internal/DefaultPickupPoints.php` | `upsert(UpsertPickupPoint $command): PickupPointView` (L25)<br>`findView(string $provider, string $code): PickupPointView` (L37)<br>`find(string $pointId, CommerceContext $context, ?string $provider = null): PickupPoint` (L40)<br>`validateSelection(PickupPointDestination $destination, Parcel $parcel, CommerceContext $context, array $items = []): PickupPoint` (L57)<br>`disable(string $provider, string $code): PickupPointView` (L31) | Сверка реального ID и проверенной пары provider/code. TwinPoint |
| `core/src/Ports/Delivery/Contracts/PickupPointProvider.php` | `shipping/src/PickupPoints/Internal/DatabasePickupPointProvider.php` | `key(): string` (L22)<br>`find(string $pointId, CommerceContext $context): ?PickupPoint` (L27) | Вклад ShippingPlugin. Контроль источника при совпадающем коде |
| `core/src/Ports/Delivery/Contracts/DeliveryOptions.php` | `shipping/src/Options/Internal/DatabaseShippingOptions.php` | `options(DeliveryRequest $request): array` (L16) | Предварительный список способов доставки для корзины |
| `shipping/src/Rates/Contracts/DeliveryRate.php` | `shipping/src/Rates/Internal/FlatRate.php` | `key(): string` (L22)<br>`price(RateInput $input): RatePrice` (L42) | Вклад ShippingPlugin. Бесплатный тариф локального метода |
| `shipping/src/Carriers/Contracts/Carrier.php` | `shipping/src/Carriers/Internal/ManualCarrier.php` | `key(): string` (L20) | Присутствие ручного перевозчика. Вызов book в пилоте отсутствует |
| `shipping/src/Options/Internal/DeliveryStage.php` | Тот же файл | `apply(QuoteState $state): QuoteState` (L51) | Конвейер котировки. Передача режима и пункта до MethodPricer |
| `shipping/src/Options/Internal/MethodPricer.php` | Тот же файл | `price(DeliveryRequest $request, ?string $onlyMethodCode = null): array` (L49)<br>`priceMethod(DeliveryRequest $request, Currency $currency, array $candidates): PricedMethod` (L73) | Внутренняя проверка цены, метода, активности и ограничений |

### Sales · T04, T14–16, D18A/B, D19B

Точки регистрации `sales/src/Laravel/Registrars/SalesRegistrar.php`, `sales/src/Plugins/SalesPlugin.php`.

| Порт или внутренний класс | Реализация на стенде | Методы исходника | Потребитель или риск |
|---|---|---|---|
| `sales/src/Carts/Contracts/Carts.php` | `sales/src/Carts/Internal/DatabaseCarts.php` | `create(CreateCart $command): CartView` (L53)<br>`addLine(AddCartLine $command): CartView` (L62)<br>`setLineQuantity(SetCartLineQuantity $command): CartView` (L68)<br>`selectDelivery(SelectDelivery $command): CartView` (L89)<br>`find(CartId $id): CartView` (L105)<br>`quote(CartId $id): QuoteResult` (L119) | Исходная проба через публичные операции. Сравнить с версиями условных команд |
| `sales/src/Common/Internal/CartRows.php` | Тот же файл | `lock(string $id): CartRow` (L54)<br>`lockOpen(string $id): CartRow` (L62)<br>`bump(CartRow $cart, array $changes = []): void` (L108)<br>`convert(CartRow $cart): void` (L119) | Различить converted и изменённую версию. Сохранить поведение старых операций |
| `sales/src/Common/Internal/CartQuoter.php` | Тот же файл | `quoteCart(CartRow $cart, DateTimeImmutable $at, bool $withDelivery = true): QuotedCart` (L39)<br>`shippingWeight(array $lines, array $snapshots): int` (L101) | Владелец доставки и входов конвейера. Проследить вес и адрес |
| `sales/src/Checkout/Contracts/Checkout.php` | `sales/src/Checkout/Internal/OrderPlacement.php` | `place(PlaceOrder $command): OrderView` (L57)<br>`placeGroup(PlaceOrder $command): PlacedOrderGroup` (L60) | Повтор прежних форматов квитанций и отказ редактирования корзины |
| `sales/src/Checkout/Internal/OrderPlacement.php` | Тот же файл | `prepare(PlaceOrder $command, CartRow $cart): Placement` (L130)<br>`checkout(PlaceOrder $command, string $scope, callable $place, callable $encode, callable $decode): OrderView\|PlacedOrderGroup` (L92) | Внутренние проверки старого пути. Сравнение только expectedTotal недостаточно для J6 |
| `sales/src/Numbering/Contracts/OrderNumberGenerator.php` | `sales/src/Numbering/Internal/SequenceOrderNumbers.php` | `key(): string` (L18)<br>`next(OrderNumbering $numbering): string` (L24) | Вклад SalesPlugin. Пропущенный порядковый номер после отката допустим |
| `sales/src/Checkout/Internal/MultiOrderPlacementCoordinator.php` | Тот же файл | `placeSingle(PlaceOrder $command, Placement $placement): OrderView` (L68)<br>`claim(Placement $placement, ?string $orderId, ?string $groupId): void` (L130)<br>`reserve(OrderId $id, Placement $placement, QuoteResult $quote): void` (L197)<br>`announce(OrderId $id, string $number, PlaceOrder $command, Placement $placement, QuoteResult $quote): void` (L212) | Тест одного размещения, исходного eventId и отката при ошибке |
| `sales/src/Common/Internal/OrderWriter.php` | Тот же файл | `insert(OrderId $id, string $number, ChannelView $channel, CartRow $cart, QuoteResult $quote, ?CustomerProfile $customer, ?ActorRef $actor, DateTimeImmutable $at, ?DateTimeImmutable $paymentDueAt): void` (L54)<br>`applyOrderChange(OrderId $orderId, int $expectedVersion, OrderExcerpt $after, string $quoteFingerprint, DateTimeImmutable $at): bool` (L142) | Изменение текущего заказа не должно менять принятый снимок |
| `sales/src/Common/Internal/OrderRows.php` | Тот же файл | `get(string $id): OrderView` (L46)<br>`hydrate(array $rows): array` (L77) | Проверка гидратации списка и сохранности состояния после смены кода |
| `sales/src/Common/Internal/OrderJournal.php` | Тот же файл | `append(OrderId $order, string $type, ?ActorRef $actor, array $data = []): void` (L34)<br>`history(OrderId $order): array` (L46) | Контроль единственной записи размещения и истории отмены |
| `sales/src/Orders/Contracts/Orders.php` | `sales/src/Orders/Internal/DatabaseOrders.php` | `list(ListOrders $query): Page` (L56)<br>`find(OrderId $id): OrderView` (L50)<br>`history(OrderId $id): array` (L65)<br>`cancel(CancelOrder $command): OrderView` (L75)<br>`expireDue(ExpireOrders $command): ExpireReport` (L92) | Панель, собственный заказ, тест отмены и истечения на отдельной копии |
| `sales/src/OrderChanges/Contracts/OrderChanges.php` | `sales/src/OrderChanges/Internal/DatabaseOrderChanges.php` | `confirm(OrderChangeId $change, int $expectedOrderVersion, ?CompensationPreference $compensation = null, ?IdempotencyKey $idempotencyKey = null, ?ActorRef $actor = null): OrderChangeConfirmation` (L96) | Проверка сохранности принятой котировки при изменении заказа владельцем |

## Поставка T14 · предлагаемые изменения владельцев

Этот раздел описывает код, которого нет в исходном срезе. В путях ниже общий корень `commerz/packages/`. Окончательно закрепить имена и типы после согласования изменения публичного API. Клиентом поставленного dist станет CheckoutAdapter. Новые порты не меняют существующих потребителей Carts, Checkout и OutboxConsumer.

| Владелец и файлы | Предложенная сигнатура и DI | Риск и тест |
|---|---|---|
| core · `core/src/Operations/Contracts/SaleTermsGuard.php`, `core/src/Operations/Internal/PgSaleTermsGuard.php` | `shared(): void` и `exclusive(): void`. В CommerzCoreRegistrar зарегистрировать сервис поверх того же подключения и Transactions | D18A. WriterFence, отказ до первого предметного захвата при неподходящем соединении |
| core и Shipping · `core/src/Ports/Delivery/Contracts/CheckedPickup.php`, `shipping/src/PickupPoints/Internal/LocalCheckedPickup.php` | `resolve(CommerceContext, PickupChoice, Parcel): SelectedPickup`. Реализация в ShippingRegistrar использует PickupPoints и проверку метода. Отсутствие реализации закрывает новый режим | D18A, D19A. TwinPoint, пункт с таким же адресом и другим физическим ID |
| core · `core/src/Ports/Delivery/Data/{PickupChoice,SelectedPickup}.php` и существующий `core/src/Quotes/Data/DeliverySelection.php` | Новый выбор с mode, методом и парой provider/code. Результат с recordId и PickupPoint. В конец DeliverySelection::__construct добавить допускающие null mode и pickupPoint | D18A. Старая адресная доставка и новый самовывоз в одном прогоне |
| Sales · `sales/src/Carts/Contracts/ConditionalCartChanges.php`, `sales/src/Carts/Internal/LockedCartChanges.php` | `quantity(ChangeQuantity): CartView`, `pickup(ChangePickup): CartView`. Зарегистрировать в SalesRegistrar. Внедрить Transactions, CartRows, разрешение вариантов и CheckedPickup для нового режима | D18B. Два изменения версии 2 с разными ключами, проходит одно |
| Sales · `sales/src/Carts/Data/{ChangeQuantity,ChangePickup}.php` | К существующему CartId обязательная ожидаемая версия с абсолютным количеством или полным выбором получения | D18A/B. Смена метода и пункта увеличивает версию один раз |
| Sales · `sales/src/Checkout/Contracts/ConfirmedCheckout.php`, `sales/src/Checkout/Internal/ConfirmedOrderPlacement.php` | `quote(QuoteOffer): OfferView`, `confirm(ConfirmOffer): PlacementReceipt` и `acceptedForOrder(OrderId): ?AcceptedOffer`. Регистрация в SalesRegistrar. Внутри владельца использовать существующие CartRows, CartQuoter, координатор, Transactions, once и защиту условий | D18A/B. Старые place и placeGroup продолжают работать, новый путь сохраняет принятие и статусы |
| Sales · `sales/src/Checkout/Data/{QuoteOffer,OfferView,ConfirmOffer,PlacementReceipt,AcceptedOffer}.php` | Типы входа и результата из [контрактов PHP](03-php.md). OfferView показывает условия и время. Закрытые ссылки остаются у Sales. PlacementReceipt хранит версию, события и исход | D18A/B. Старые квитанции и форматы читаются при возврате |
| Sales · `sales/src/Checkout/Internal/TermsV1.php` и `sales/src/Checkout/Internal/CheckoutOffers.php` | `TermsV1::fromQuote(QuoteResult, SelectedPickup, SaleContext): array`. `CheckoutOffers::issue`, `lock`, `accept`, `acceptedForOrder` работают с предложением по [протоколу](04-confirmation.md). Закрытый `sales/src/Checkout/Internal/SaleContext.php` связывает область и проверенные псевдонимы | D18A. SameMoney, SamePublicOffer и проверка канонизации после чтения JSONB |
| core · `core/src/Outbox/Contracts/CurrentDelivery.php` и `core/src/Outbox/Internal/ActiveDelivery.php` | `attemptFor(string $eventId): int`. Через CommerzCoreRegistrar передаётся контекст обработки. Relay устанавливает и очищает контекст для одного захвата | D25B. LateWorker и отказ запроса контекста после завершения |
| core · существующий `core/src/Outbox/Internal/OutboxRelay.php` | Сохранить публичную форму consumer. Внутри relay предложены `finishOwned`, `deferOwned`, `stopOwned` с ID и номером попытки. Политика применяется только к выделенному демо-событию | D25A/B. Пропущенный ответ, третья потерянная аренда и ложная квитанция |

При повторной поставке выполнить P1 и P4 заново. В отчёт diff включить регистрацию каждого интерфейса, совместимость сериализации, закрытие обходного маршрута, регрессии из [отладки](../../examples/commerce/debug.md) и фактический pin. Экран продавца проверять после отмены. Отдельно убедиться, что ни создающее, ни отказавшее подтверждение не открывает коммерческие данные профилю CMS.
