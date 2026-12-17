# FlexStore · демо T15

Профиль Store использует Commerz 0.1.20261217 и отдельную установку с тестовыми корнями доверия. Шаг `storefront.v1` после назначения роли сохраняет в `dlv_steps` привязку `v1` к варианту MUG-01. Повтор установки не пополняет склад. Витрина доступна на `/shop`, экран оператора с правом `orders` на `/admin/orders`. Для остановки продаж задайте `storefront.salesOpen=false` в конфигурации выпуска и обновите кеш конфигурации. Квитанции и история сохраняются.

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
