# J08 · `FlexStore`: 20× гонки, `TwinPoint` и подписанный Outbox

- **Контракты:** [K09](../specs/contracts/K09-flexstore-checkout-and-signed-outbox.md)
- **Эталон:** [store-checkout-and-outbox.json](../golden-vectors/store-checkout-and-outbox.json) · **Фаза:** [P10](../phases/P10.md)

## Пошаговый сценарий

1. Собрать и прогнать тесты `products/store/core` **без установленных пакетов `FlexCMS\*`**.
2. Физический товар `129900` (`RUB`), остаток `1`, самовывоз (`LocalPickup`, без адреса покупателя).
3. Выполнить `QuoteCart` → получить `terms.v1` + `execution_refs` + `terms_hash`.
4. Прогнать **20 повторов на двух PG-соединениях с детерминированными барьерами** для каждого типа гонки:
   - Две корзины на остаток `1` → ровно 1 победитель.
   - Два одновременных `confirm` с одним ключом → ровно 1 заказ, 1 резерв, 1 событие `sales.order_placed`, `cmz_carts.version = 4` (в квитанции `3`).
   - Вставка приоритетного прайса параллельно с `confirm` (`SaleTermsGuard` `(1129142785, 1)`).
5. Перевести `salesOpen = false`: проверить, что новый ключ получает `403 store_restricted`, а повтор принятого ключа возвращает прежнюю квитанцию `201`.
6. Проверить `OutboxDispatcher` + `SignedExchange`: попытка 1 → `POST`; попытка 2 → **сначала подписанный `GET`**, `POST` только при подписанном `404`.

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `StoreCoreNoCms` | AST-скан `products/store/core` | 0 импортов `FlexCMS\*` | Связность торговли с CMS |
| `TwinPointRejected` | Тот же адрес и итог, другой `pickupPointId` | `409 quote_changed` | Проверка только по сумме/адресу |
| `SilentRemapRejected` | Те же `terms`, другой UUID за `v1` | `409 quote_changed`, 0 резервов | Пропуск проверки `execution_refs` |
| `StickyConflict` | `cart_changed` → новый заказ → повтор старого ключа | Исходный `cart_changed` | Подмена сохранённого отказа |
| `UnsignedProxy404` | На попытке 2 прокси вернул неподписанный `404` | Временный retry, **без** `POST` | Дубль внешнего эффекта |
| `LegacyReplayAlive` | Очистка просроченных квитанций на 31-й день | Успешные `confirm` квитанции не удалены | Потеря истории заказа |
| `Attempt3Exhausted` | 3 истёкшие попытки `OutboxDispatcher` | `available_at = 'infinity'` (`needs_review`) | Бесконечный цикл отправки |

## Пороги приёмки
- 20/20 чистых гонок каждого типа; 0 лишних таблиц поверх `cmz_outbox_messages`; `sendSecret !== replySecret`.
