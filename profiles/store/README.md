# FlexStore · демо T15

Профиль Store использует Commerz 0.1.20261217 и отдельную установку с тестовыми корнями доверия. Шаг `storefront.v1` после назначения роли сохраняет в `dlv_steps` привязку `v1` к варианту MUG-01. Повтор установки не пополняет склад. Витрина доступна на `/shop`, экран оператора с правом `orders` на `/admin/orders`. Для остановки продаж задайте `storefront.salesOpen=false` в конфигурации выпуска и обновите кеш конфигурации. Квитанции и история сохраняются.

## Совместимость поставки P6 · T25

Шесть семейств `commerz`, `commerz-catalog`, `commerz-inventory`, `commerz-pricing`, `commerz-sales`, `commerz-shipping` закреплены в workspace, origins и Store lock на `0.1.20261217`, исходник `feat/flexcms-w1-p6@f29f9fdecae70edb51129806df8e60106b707f67`. В CMS этих пакетов нет. `ReadWorkspace` проверяет SHA-256 и SHA-1 dist, затем `CompileProfile` сверяет installed metadata и каждый файл vendor до boot. При прежнем номере версии другой архив недопустим. Повторная проверка: `tests/Acceptance/Wave2/CommerzProvenanceTest.php` на cms и store, ProfileCompositionTest и SchemaReplayTest на обоих профилях; PickupProbeTest, ParallelPlacementTest и CheckoutBoundaryTest — только на отдельной БД P6 Store.

Проверенный через GitHub API 17.12.2026 срез [main@b67a0dd1953074ee1dee4f1754199313ef2b7b18](https://github.com/axiomasoft/commerz/commit/b67a0dd1953074ee1dee4f1754199313ef2b7b18) **diverged** относительно P6: [сравнение](https://github.com/axiomasoft/commerz/compare/f29f9fdecae70edb51129806df8e60106b707f67...b67a0dd1953074ee1dee4f1754199313ef2b7b18) даёт ahead=1, behind=4, общий предок `8496d124f3e31c0c8c063cb5296a76b090432ef3`. Ветка P6 на момент проверки указывает на закреплённый SHA. Включение P6 в main не доказано; подтверждения squash от владельца нет. Успех P6 не доказывает merge и не описывает состояние main после этого среза.

В этом main добавлены `qty_unit`/`qty_scale`, масштабированное количество и `BeforeCheckout::dispatch` для делегирования корзины без местного размещения. Закреплённый P6 использует целое количество, `ConditionalCartChanges` и местный `ConfirmedCheckout`; смешивать эти версии нельзя. Штатный путь: Storefront routes → команды SetQuantity/SelectPickup/PlaceOrder → CartAccess::write (WorkScopeRunner внутри транзакции) → порты Commerz → владельцы записи Commerz. Дополнительное подключение не требуется. При равной сумме смена пункта или условий каталога требует новой оферты; WriterFence/SaleTermsGuard проверяются CheckoutBoundaryTest. Для возврата используется тот же проверенный dist с сохранённой БД: повтор ключа возвращает одну квитанцию, один заказ и резерв; старые квитанции проверяются также после отмены и prune. Слияние, выпуск и смена пина принадлежат владельцу Commerz. Любой новый dist требует повторной приёмки. Поставка разрешена только для закрытого локального testMode; внешняя публикация, реальные продажи, платежи и сообщения исключены при любом результате.

## Пример для T16

Сохраните cookie и заголовок `X-CSRF-Token` из ответа на `GET /api/v1/offers?ids=v1`. Передавайте их при каждом POST с JSON и новым UUID в `Idempotency-Key`. Для повтора команды сохраните ключ и тело.

| Запрос после /api/v1 | Тело |
|---|---|
| POST /carts | `{}` |
| POST /carts/{id}/quantity | `{"expectedVersion":1,"variantId":"v1","quantity":1}` |
| POST /carts/{id}/pickup | `{"expectedVersion":2,"pickupRef":{"provider":"local","code":"p1"}}` |
| POST /carts/{id}/quotes | `{"expectedVersion":3}` |
| POST /orders | Из предложения передайте cartId, cartVersion, offerId, termsHash и total под именем expectedTotal |
| GET /orders/{orderId} | В той же сессии |

Предложение действительно 15 минут. Хеш вычисляет Commerz по исходным terms. В версии T14 вариант указан в `lines[].alias`, пункт выдачи в `delivery.pickupPoint`. Итог за одну кружку с самовывозом равен 129900 копейкам. Оплата не проводится.

На одноразовой БД Store проверка `DemoSeedTest::testCurrentOffer` воспроизводит непроданную фикстуру J5 через команды владельцев. Она собирает b1 и b1-studio-1, публикует /delivery до g43/r9, проверяет front-7 и возвращает цену после пробного изменения. Проверки `testBrowser` и `testApi` начинают с независимых чистых установок.
