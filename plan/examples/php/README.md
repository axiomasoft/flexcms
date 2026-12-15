# Одно чтение из PHP, Blade и HTTP

[Эскиз типов и адаптеров](list-offers.php.example) показывает задуманный интерфейс `FlexStore\Storefront`. В [T12](../../product-launch/wave1/tasks/T12.md) воспользоваться тем же порядком для редакционного `ListPickupPoints` на подменяемом источнике. В [T15](../../product-launch/wave1/tasks/T15.md) подключить реальную торговую часть. Комплект CMS не содержит класса витрины. Образец не загружает приложение и не выполнялся.

## Один прямой вызов

```php
use FlexStore\Storefront\Data\OfferSelection;
use FlexStore\Storefront\Queries\ListOffers;

// $scope и $guest уже проверены хостом. $listOffers — ListOffers из DI.
$selection = new OfferSelection(ids: ['v1']);
$result = $listOffers->handle($scope, $guest, $selection);
```

Ответ — `OfferList`. Для невидимого варианта список пуст. Сравнить `PublicOffers::project($result)` с [J5](../golden-vectors/J5/offers.json). Для HTML взять тот же `$result` и форматировать копейки строковой операцией либо профильным форматтером. Не разбирать подписанную сумму из текста кнопки. Схема [offer-list](../schemas/offer-list.json) проверяет типы транспорта.

Импорты `FlexCMS\Sites\SiteScope` и `FlexCMS\Sites\Viewer` соответствуют предложенному корню `packages/sites/src/`. Перед переносом сверить FQCN с T03. DTO положить в `packages/storefront/src/Data/`. Классы `Http` — в `src/Http/`, пробный обработчик CoreX и его проверяемую привязку — в `tests/Support/`. В образце несколько пространств имён объединены для чтения. В проекте их разнести на файлы по классам.

## Где находится проверка

1. Публичный GET `/api/v1/offers?ids=v1` входит через OffersController. Реализация `PublicOfferAccess::forRequest` берёт сайт из проверенного назначения домена, проверяет публикацию и политику гостевого входа. Присланный siteId не меняет SiteScope. До разбора параметров отклонить повторяющийся параметр ids, чтобы HTTP-библиотека не потеряла первое значение. Массив или лишнее поле отвергает `PublicOffers::read`.
2. `OfferSelection` проверяет число входных ID до удаления повторов. Для студийной подборки применить те же границы при входе в операцию. Обработчик ListOffers отдельно контролирует права на поля, текущий канал, публикацию и получение цены. Замену `OfferSource` и группировку вызовов разобрали в [чертежах PHP](../../specs/commerce/03-php.md).
3. У закрытого адаптера теста на входе действительные principal и клиент. В существующем `corex/packages/operations/src/Invocation/Laravel/AuthenticatedOperationContext.php` метод `resolve(Request, InvocationMetadata): ClientRequestContext` отклоняет отсутствие principal или client ID с 401. Передача обработки в `CoreXOffersHandler` допустима только через защищённый транспорт после его проверок. Этот тестовый обработчик использует реальную сигнатуру `corex/packages/core/src/Invocation/Contracts/OperationHandler.php`. Политику C2 заново проверяет `VerifiedOfferAccess::forClient`. Наличие объекта контекста само по себе право не даёт.
4. В ответе сохраняется явный перечень полей. Дополнительный атрибут внутреннего объекта не попадает наружу. У обработчика ошибок хоста преобразовать недопустимый вход в 422 invalid_input. Ошибку сборки актуального предложения вернуть как контролируемую недоступность 503. Внутренние тексты исключений не сериализовать.
5. Сравнить PHP, DOM и JSON по кортежу J5, включая строковые копейки и булеву доступность. Повторить на s2 и снова s1 с исключением посередине. Для защищённого канала при равных условиях получить те же разрешённые значения. Отдельно воспроизвести 401 до вызова обработчика. В тесте зафиксировать количество обращений к ListOffers и отсутствие HTTP между блоком и операцией.

[Открытые маршруты](../../specs/contracts/README.md) · [Сценарии магазина](../commerce/README.md) · [Контроль форматов](../schemas/README.md)
