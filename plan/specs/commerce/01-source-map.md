# От первого чтения до внешнего эффекта

Состояние на `949a8bd7e8e5`. Все пути в первых двух таблицах от `commerz/packages/` существуют. Внутренние классы используются при отладке и в тестах соответствующего владельца. Из FlexStore доступны публичные порты. Каждую строку сверить повторно с полным хешем реально выбранного выпуска. Отличие пути само по себе не доказывает изменения поведения.

## Где проверить чтение и способ получения

| Файл и символ | Наблюдение по источнику | Что различает опыт |
|---|---|---|
| `core/src/Context/CommerceContext.php`, `for` | Канал, валюта, язык, UTC. Классу неизвестен сайт | Привязка s2 должна закончиться отказом до вызова порта s1 |
| `catalog/src/Projection/Contracts/StorefrontProjection.php`, `list` | Входом служат условия поиска по проекции | Приостановить обновление и заменить цену в источнике. Старая сумма в следующем ответе означает ошибку сборки |
| `catalog/src/Variants/Internal/VariantSellables.php`, `resolve` и `reason` | Принимает UUID, проверяет статус продукта и варианта, публикацию канала и интервал от включительной нижней до исключительной верхней границы | Пробовать секунду до и точно в available_until. Скрытый товар отсутствует. У нескольких вариантов проверить число SQL |
| `pricing/src/Prices/Internal/DatabasePriceResolver.php` и `core/src/Ports/Prices/Contracts/PriceResolver.php` | Ответ в порядке запросов. Источник и включение налога находятся в ResolvedPrice | Поменять порядок двух ссылок с разной ценой. Удалить действующий прайс на отдельной копии |
| `inventory/src/Availability/Internal/DatabaseAvailability.php`, `core/src/Ports/Stock/Data/LineAvailability.php` | `isSufficient()` принимает безлимитный остаток null | Для tracked в пилоте null означает непригодную сборку. Проверить отвязанный вариант отдельно |
| `sales/src/Carts/Internal/DatabaseCarts.php`, `selectDelivery` | Сохраняет метод и предоставленную точку. При режиме с пунктом и пропущенной точке возможен сохранённый прежний выбор | Запретить неполный новый выбор на границе. Переключить с самовывоза на адресную доставку и проверить очистку |
| `sales/src/Common/Internal/CartQuoter.php`, `quoteCart` | В обеих ветвях выбора в расчёт уходит адрес. У группы свой набор строк | Раздельно проследить обычную корзину и одну группу. В W1 группа нужна как регрессия старого API |
| `core/src/Quotes/Data/DeliverySelection.php` → `shipping/src/Options/Internal/DeliveryStage.php` | В исходном конструкторе три поля. При создании DeliveryRequest теряются режим и пункт | Зафиксировать до и после. Сохранить перенос пересчитанной цены посылки и её веса |
| `core/src/Ports/Delivery/Data/DeliveryRequest.php` → `shipping/src/Options/Internal/MethodPricer.php`, `priceMethod` | Поля уже предусмотрены. Проверка точки выполняется только при наличии объекта и проверяющего сервиса | Менять режим и доступность отдельно. Провал при успешной цене на подтверждении отсутствующей точки |
| `shipping/src/PickupPoints/Internal/DefaultPickupPoints.php`, `findView` и `validateSelection` | По паре можно прочитать запись в любом состоянии. Физические ограничения проверяются отдельным путём | Проверить статус, provider, code, режим, вес. Архивная запись не является разрешением на выдачу |
| `shipping/src/PickupPoints/Data/PickupPointView.php`, `toPickupPoint` | В `PickupPoint.id` попадает code. У ряда есть собственный типизированный ID | Подменить реальную запись тем же кодом в отдельной фикстуре. Контроль execution_refs должен сработать |
| `pricing/src/Calculation/Internal/TaxStage.php`, `apply` и `items` | Налоговая зона использует адрес из DeliverySelection. У тарифа свой класс | Зафиксировать две строки demo даже при нулевой сумме. Отсутствие налога и явный ноль различать |

## Где проверить принятие

| Файл и символ | Что уже делает | Что измерить при доработке |
|---|---|---|
| `sales/src/Checkout/Internal/OrderPlacement.php`, `prepare` | Сначала котировка, затем проверка физического адреса и ожидаемой суммы | Старый вызов с самовывозом проходит без адреса гостя, курьерская ветвь защищена. Для нового порта расчёт под блокировками |
| `sales/src/Common/Internal/CartRows.php`, `lockOpen`, `convert` | Обычная правка увеличивает версию. Прежняя конвертация оставляет её прежней | После нового confirm ровно 3 → 4, исходный отпечаток place и placeGroup читается |
| `core/src/Operations/Internal/DatabaseTransactions.php`, `run` | Внешний вызов задаёт lock_timeout, вложенный открывает точку сохранения | После исключения увидеть откат вложенной записи и сохранение внешней квитанции только у перечисленных отказов |
| `core/src/Operations/Internal/DatabaseOperationReceipts.php`, `once` | Атомарный захват и чтение сохранённого результата, отдельные work / encode / decode | Оба участника видят одинаковый предметный результат, decode обходит новый расчёт |
| `sales/src/Checkout/Internal/MultiOrderPlacementCoordinator.php` | claim, номер, запись, резерв, события. Внутри announce создаётся eventId | Новый внутренний результат должен передать этот же ID в квитанцию. Измерить ожидание у выдачи номера |
| `inventory/src/Reservations/Internal/DatabaseReservations.php`, `reserve` → `inventory/src/Common/Internal/StockLedger.php`, `lock` | Уровни берутся в порядке stock_item_id, location_id, `FOR NO KEY UPDATE` | Две корзины на одну единицу, затем два товара в обратном порядке. Один захват всего набора уровней |
| `sales/src/Common/Internal/OrderWriter.php`, `sales/src/Orders/Data/OrderView.php` | Хранятся строка, деньги, адресные поля, состояния. В `core/src/Quotes/Data/DeliveryCharge.php` нет полного снимка пункта | После смены адреса восстановить принятый из снимка Sales при недоступном справочнике |
| `core/src/Operations/Internal/Console/PruneOperationsCommand.php` | Очистка по created_at квитанций и delivered_at сообщений | На 31-й день должен сохраниться успешный confirm. Доступ к истории сохраняется при очистке доставленного сообщения |
| `core/src/Outbox/Internal/OutboxRelay.php` | Забирает готовые сообщения с пропуском заблокированных. Текущие записи успеха и ошибки проверяют ID | Два обработчика одной строки по разные стороны срока аренды. Устаревший обновляет ноль строк |

## Какие тесты расширить у владельца

Новые проверки разместить рядом с `core/tests/Feature/{OperationReceiptsTest,OutboxTest}.php` и `shipping/tests/Feature/Options/DeliveryStageTest.php`. Самостоятельно проверить `shipping/tests/Feature/PickupPoints/PickupPointsFeatureTest.php` и `sales/tests/Feature/Carts/SplitDeliveryAndPickupCartTest.php`. Замкнуть эти два набора через `commerz/tests/EndToEnd/ConfirmedPickupTest.php`, это будущий файл.

Сохранить прежние `sales/tests/Feature/Checkout/{PlacementTest,PlacementConcurrencyTest}.php` и `sales/tests/Checkout/MultiOrderPlacementTest.php`. При преждевременной сериализации отдельно расширить `inventory/tests/Feature/Reservations/ReservationConcurrencyTest.php`. В отчёте различать прошедшую проверку, зафиксированный исходный отказ и отсутствие наблюдения.
