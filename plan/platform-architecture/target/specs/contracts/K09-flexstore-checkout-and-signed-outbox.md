# K09 · `FlexStore`: `ConfirmedCheckout`, `SaleTermsGuard` и подписанный Outbox

- **Версия:** 2.0 · **Владелец:** `products/store/core` (`0 FlexCMS\*`) поверх `extra/vendors/commerz`
- **ADR:** [ADR-010](../../adr/ADR-010-commerce-boundary-flexstore-and-commerz.md)
- **DDL:** [05-store-extensions-forms-chat.md](../ddl/05-store-extensions-forms-chat.md) · **Upstream:** [UR-04](../upstream-requests/UR-04-commerz.md)
- **Эталонный вектор:** [store-checkout-and-outbox.json](../../golden-vectors/store-checkout-and-outbox.json)
- **Маршруты:** [J08](../../journeys/J08-flexstore-checkout-races-and-outbox.md) · **Фаза:** [P10](../../phases/P10.md)

## 1. Блокировка условий `SaleTermsGuard` (PG 17)

- Фиксированная пара 32-битных ключей на всех релизах: **`(1129142785 [0x434D5A01], 1)`**.
- `shared()` — чтение каталога, котировка `QuoteCart`, подтверждение `ConfirmedCheckout::confirm`.
- `exclusive()` — **любые** изменения цен, налогов, каталога, доступности канала, тарифов, точек самовывоза, связей со складом, политики продаж (`salesOpen`) и прав доступа.
- Захват выполняется **отдельным SQL-оператором ДО чтения доменных строк** под `READ COMMITTED`. Повторное использование прежнего ORM-кэша после ожидания запрещено.

## 2. Шесть независимых проверок `T2` внутри `ConfirmedCheckout::confirm`

Время `T2 = clock_timestamp()` в UTC фиксируется после захвата блокировок. Внутри вложенного `SAVEPOINT`:

1. `Fingerprint::of(saved.terms) === saved.terms_hash` (иначе — порча хранилища, НЕ `quote_changed`).
2. `saved.terms_hash === input.termsHash`.
3. `Fingerprint::of(recalculated.terms) === saved.terms_hash`.
4. `actual.execution_refs === saved.execution_refs` (ловит `TwinPoint`: одинаковый адрес, другой `pickupPointId` или подмена alias!).
5. `actual.total === input.expectedTotal === saved.total` (`{"minor":"129900","currency":"RUB"}`).
6. `cart.version === saved.cart_version === input.cartVersion`.

**Порядок транзакции:**
1. `Transactions::run` (`READ COMMITTED`) → `SaleTermsGuard::shared()` → проверка доступа к своей корзине (`CartAccess::assertOwned()`).
2. `OperationReceipts::once('sales.confirm_offer.v1', scopedKey, inputFingerprint)`.
3. **Точный повтор** возвращает сохранённую квитанцию сразу (даже при `salesOpen = false`!).
4. Для **нового ключа**: проверка `salesOpen` (иначе `403 store_restricted`) → `SAVEPOINT` → lock корзины/оферты → окно `[issued_at, expires_at)` → 6 проверок `T2` → claim `cmz_cart_placements` → `cmz_orders` → резерв Inventory → outbox `sales.order_placed` v1 → условный `cmz_carts` (`open → converted`, версия `+1` только для нового пути!) → принять `cmz_checkout_offers`.
5. **6 терминальных отказов** откатывают только `SAVEPOINT` и сохраняются в `cmz_operation_receipts`: `cart_already_placed`, `cart_changed`, `quote_changed`, `pickup_unavailable`, `offer_expired`, `insufficient_stock`. Технические/C2/C8 сбои откатывают всю внешнюю транзакцию.

## 3. Коды ошибок `ConfirmedCheckout`

| HTTP / `code` | Поведение клиента |
|---|---|
| `201` (в т.ч. повтор) | Та же квитанция принятия; при повторе `Idempotent-Replayed: true` |
| `400 missing_idempotency_key` / `422 invalid_input` | Исправить запрос |
| `403 store_restricted` | Новые продажи закрыты; повтор старого ключа остаётся доступен |
| `404 not_found` / `403 forbidden` | Не раскрывать существование чужой квитанции |
| `409 idempotency_conflict` | Изменён ввод на занятом ключе |
| `409 cart_changed`, `quote_changed`, `offer_expired`, `pickup_unavailable`, `insufficient_stock`, `cart_already_placed` | Перечитать корзину / запросить новую котировку |

## 4. Подписанный Outbox-обмен (`OutboxDispatcher` + `SignedExchange`)

- Поверх существующей `cmz_outbox_messages` (0 дополнительных таблиц).
- Тело `sales.order_placed` v1 — ровно 7 канонических полей: `source`, `eventId`, `type`, `version`, `testMode`, `scopeRef`, `orderId` (0 PII и внутренних цен).
- HMAC-SHA256 строка подписи (9 строк через `\n`): `v1\n{keyId}\n{METHOD}\n{canonicalPath}\n{statusOrDash}\n{timestamp}\n{deliveryId}\n{attemptId}\n{bodySha256}`. **`sendSecret` и `replySecret` строго различны.**
- **Протокол попыток:** попытка 1 → `POST`; попытка ≥ 2 → **строго подписанный `GET` сначала**, `POST` разрешён только при криптографически подписанном `404` (неподписанный `404` прокси считается временным сбоем).
- **Аренда и остановка:** `FOR UPDATE SKIP LOCKED`, lease 300 с, макс. 3 попытки, backoff 30 с / 60 с, истёкшая 3-я попытка → `available_at = 'infinity'` (`needs_review`). Порядок блокировок с `RotateRestoreEpoch`: `sys_installations → cmz_outbox_messages`.
