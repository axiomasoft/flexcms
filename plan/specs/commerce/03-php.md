# PHP 8.5 · адаптеры и порты подтверждения

Проект размещения в `packages/storefront/src/`. Принимают [SiteScope и Viewer](../../product-launch/wave1/specs/C2.md) для каждого вызова. Типы в сигнатурах предложены для обсуждения с владельцами. HTTP и Blade преобразуют ввод до вызова, после получения результата занимаются представлением. Работающие классы Commerz перечислены в [карте](01-source-map.md).

## Входы Store

| Файл | Проект сигнатуры | Решение обработчика |
|---|---|---|
| `Contracts/OfferSource.php` | `select(SiteScope, Viewer, OfferSelection): array` | Упорядоченный список публичных ID. Внутренние ссылки, флаги, цены и запросы SQL в возвращаемых данных запрещены |
| `Queries/ListOffers.php` | `handle(SiteScope, Viewer, OfferSelection): OfferList` | Лимит, видимость и пакетное чтение с проверкой ответов |
| `Access/CartAccess.php` | `assertOwned(SiteScope, Viewer, CartId): CartGrant` | Проверка области, привязки, субъекта, поколения доступа, отсутствия отзыва и текущей эпохи C2 |
| `Commands/CreateCart.php` | `handle(SiteScope, Viewer, CreateCartInput): CartResult` | Отдельный ключ. Carts::create и вставка в str_cart_access на том же соединении |
| `Commands/SetQuantity.php` | `handle(SiteScope, Viewer, SetQuantityInput): CartResult` | Целое количество для одного варианта. Ноль удаляет строку. Верхний предел из Sales |
| `Commands/SelectPickup.php` | `handle(SiteScope, Viewer, SelectPickupInput): CartResult` | provider и code по списку канала. Код метода и режим берутся из доверенного назначения |
| `Commands/QuoteCart.php` | `handle(SiteScope, Viewer, QuoteCartInput): OfferResult` | Ожидаемая версия открытой корзины. Снимок и срок даёт Sales |
| `Commands/PlaceOrder.php` | `handle(SiteScope, Viewer, PlaceOrderInput): PlacementResult` | Точная команда J6. Ошибка владельца переводится в код C7, признак повтора принадлежит метаданным ответа |
| `Queries/ReadOrder.php` | `handle(SiteScope, Viewer, OrderInput): OrderResult` | Только публичные поля текущего заказа и известные значения принятых условий |

Во входе команды записи отдельный `clientKey`. API читает его из заголовка, HTML из поля формы. У веб-формы десятичные поля приходят строкой. Для quantity принять каноническую запись целого и проверить предел до преобразования. Для JSON требовать тип int. Числа с плавающей точкой и bool отклонять. Для minor требовать строку в обоих адаптерах. Проверять, что значение представимо в Money без округления, валюту и знак. Запретить параметрам тела задавать subject, testMode, seller, channel и адрес доставки. Все отказы формы сохраняют выбранное представление без выдачи чужого ресурса.

## Сборка одной группы предложений

`Queries/ListOffers.php` координирует `Commerz/OfferReader.php`. Группировка по [C6](../../product-launch/wave1/specs/C6.md) ограничена запросом. Уникальность восстанавливать в двух местах. Убрать повторяющиеся v1 после проверки лимита входа и до вызова остатков проверить, что разные псевдонимы не указывают на одну товарную ссылку. Для W1 неоднозначность конфигурации останавливает публикацию. Проверять кандидатов заменяемого источника теми же правилами.

Существующие порты используют разные правила индексации. В примере `$refs` уже упорядочены, проверены по разрешённому набору и сопоставлены с ID.

```php
$ctx = CommerceContext::for($channel, Currency::of('RUB'), 'ru', $at);
$items = $sellables->resolveMany($refs, $ctx);
$visible = array_values(array_filter(
    $refs,
    static fn (SellableRef $ref) => $items[(string) $ref]->purchasable
));
if ($visible === []) {
    return new OfferList(items: []);
}
$amounts = $prices->resolveMany(array_map(
    static fn (SellableRef $r) => new ResolvePrice($r, 1),
    $visible
), $ctx);
$availability = $stock->check(new CheckAvailability($channel, array_map(
    static fn (SellableRef $r) => new AvailabilityLine($r, 1),
    $visible
)));
foreach ($visible as $i => $ref) {
    $stockLine = $availability->line($ref);
    $price = $amounts[$i] ?? throw new OfferReadFailed();
    if ($stockLine?->available === null || !$price->unit->currency->equals($ctx->currency)) {
        throw new OfferReadFailed();
    }
    $result[] = new OfferItem(
        $aliases[(string) $ref],
        $items[(string) $ref]->name,
        new PriceData((string) $price->unit->amountMinor, $ctx->currency->code),
        $stockLine->isSufficient(),
    );
}
```

Это фрагмент для одной группы одинаковых физических позиций с включённым налогом. Дополнительно сверить полноту соответствий, число ответов, количество requested, тип товара, активный канал, продавца и включение налога. Пропущенная скрытая ссылка не открывает данных о ней. Нарушение контракта порта или недоступный источник дают 503. Показанный остаток не гарантирует резерв. Потребитель использует одну согласованную группу данных с основной БД под общей защитой условий. Для стенда единственное чтение доступности завершает группу. При смене остатков новый запрос перечитывает их.

## Что согласовать с Commerz

Новые интерфейсы лежат в указанных пакетах владельца. `Sales` не зависит от PHP-типов FlexStore или Shipping. Подключать реализацию Shipping через core. Для старых потребителей не добавлять обязательных методов к существующим интерфейсам.

```php
// core/src/Ports/Delivery/Contracts/CheckedPickup.php
interface CheckedPickup
{
    public function resolve(CommerceContext $context, PickupChoice $choice, Parcel $parcel): SelectedPickup;
}

// sales/src/Carts/Contracts/ConditionalCartChanges.php
interface ConditionalCartChanges
{
    public function quantity(ChangeQuantity $change): CartView;
    public function pickup(ChangePickup $change): CartView;
}

// sales/src/Checkout/Contracts/ConfirmedCheckout.php
interface ConfirmedCheckout
{
    public function quote(QuoteOffer $query): OfferView;
    public function confirm(ConfirmOffer $input): PlacementReceipt;
    public function acceptedForOrder(OrderId $id): ?AcceptedOffer;
}
```

- `SelectedPickup` возвращает проверенную пару, реальный ID записи, `PickupPoint` с текущим адресом, именем, часами и режимом. Получить назначения для расчёта через `toDestination()`. Убедиться в совпадении разрешённого канала метода и режима. Sales получает фактическую посылку из своих строк. В W1 при недоступном порте самовывоз закрыт.
- `ChangeQuantity` содержит CartId, ожидаемую версию, SellableRef и количество. `ChangePickup` содержит CartId, версию и `PickupChoice` с provider, code, methodCode, mode. Внутри владельца захватить lockOpen, сравнить версию, изменить строку или метод с точкой за одну правку, вернуть каноническую корзину. Для идентичного значения оставить версию неизменной, как в DatabaseCarts. Квитанция повтора проверяется раньше версии.
- `QuoteOffer` передаёт CartId, версию и проверенное сопоставление хоста. `ConfirmOffer` несёт пять полей T1, пространство ключа и проверенную область. Новый адаптер получает через доверенный локальный порт соответствие псевдонимов и допуск новой продажи в ветви work. При повторе не обращаться к изменившимся цене или точке.
- `PlacementReceipt` представляет одно из двух состояний. Успех содержит неизменяемые поля подтверждения и служебную связь eventId. Законченный отказ содержит типизированный код. Признак декодирования сохранённого результата выставляется только при выдаче. `acceptedForOrder` вызывается из адаптера с проверенными SiteScope, Viewer и принадлежностью заказа. null допустим для доказанно старых продаж.

В `Commerz/CheckoutAdapter.php` держать единственную границу преобразования типов. Обёртка Store начинает внешнюю транзакцию и проверяет C2. Для confirm единственный `once` размещён внутри Sales. Для прочих записей обёртка вызывает `once` владельца с областью конкретной операции, затем локальный порт и разрешённое сохранение связи корзины. Не вкладывать второй кэш повторов. Вернуть ответ только после внешней фиксации.
