# ADR-010: Граница торговли `FlexStore` и интеграция с `Commerz`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K09](../specs/contracts/K09-flexstore-checkout-and-signed-outbox.md)
- **Связанные спецификации:** [05-store-extensions-forms-chat.md](../specs/ddl/05-store-extensions-forms-chat.md), [07-store-extensions-forms-chat-migrate.md](../specs/classes/07-store-extensions-forms-chat-migrate.md)
- **Связанные заявки upstream:** [UR-04](../specs/upstream-requests/UR-04-commerz.md)
- **Связанные маршруты:** [J08](../journeys/J08-flexstore-checkout-races-and-outbox.md)
- **Связанные фазы:** [P10](../phases/P10.md)

## Контекст

Текущий `packages/storefront` смешивает независимую торговую логику (`Commerz`, корзина, `ConfirmedCheckout`, `OutboxDispatcher`, `SignedExchange`, `ManageCatalog`) и интеграцию с CMS (`OfferGrid` блок, `BlockSnapshotRegistry`, `BlockPreviewRegistry`, `ReservedSubtreeRegistry`, `FlexCMS\Sites\*`). При этом аудит реального `extra/vendors/commerz` (`dea33caa`) подтвердил, что **`ConfirmedCheckout`, `cmz_checkout_offers`, `TermsV1` и `SaleTermsGuard` (`pg_advisory_xact_lock_shared(1129142785, 1)`) уже реализованы в upstream** — остаются лишь 3 точечных DDL-усиления ([UR-04](../specs/upstream-requests/UR-04-commerz.md)).

## Решение

1. **Строгое расщепление `packages/storefront` в `products/store/`:**
   - **`products/store/core` (`FlexStore\Core\`):** самостоятельный торговый движок над `Commerz\{core,catalog,pricing,inventory,shipping,sales}` + `CoreX\{core,operations,access,intl,search,notifications,webhooks}` + `str_cart_access`, `str_catalog_links`, `str_catalog_requests`. **0 зависимостей от `FlexCMS\*`** — проверяется `StoreCoreIsolationArchTest`! Может запускаться и проходить тесты в headless/API-режиме без установленной CMS.
   - **`products/store/cms-bridge` (`FlexStore\CmsBridge\`):** тонкий мост к `FlexCMS\{site,content,publication,render,blocks}` — блок `store.offer-grid`, `OfferGridPreviewProvider`, `OfferGridSnapshotProvider`, `OfferGridApiProjector`, `ShopReservedSubtreeContributor` (`/shop`).
   - **4 опциональных аддона:** `products/store/{promotions,b2b,subscriptions,stored-value}` (только в `editions/store-enterprise`).
   - **Dev-демо:** `examples/store-demo` (исключается из prod-сборок).

2. **Транзакционные инварианты `ConfirmedCheckout` (сохранены 1-в-1 из Wave 1):**
   - `SaleTermsGuard`: PG 17 транзакционная advisory-блокировка с фиксированной парой `(1129142785 [0x434D5A01], 1)` — `shared()` на чтение/котировку/оформление (отдельным SQL **до** чтения доменных строк под `READ COMMITTED`), `exclusive()` на любые правки цен/налогов/каталога/доставки/склада/доступа/политики продаж.
   - 6 независимых равенств на `T2` внутри вложенного savepoint: (1) хеш сохранённых `terms.v1` == `terms_hash`, (2) `terms_hash` == `input.termsHash`, (3) хеш пересчитанных `terms.v1` == `terms_hash`, (4) `actual.execution_refs == saved.execution_refs` (ловит `TwinPoint`), (5) `actual.total == input.expectedTotal == saved.total`, (6) `cart.version == saved.cart_version == input.cartVersion`.
   - Ровно 6 терминальных кодов отказов откатывают savepoint и фиксируются в `cmz_operation_receipts`: `cart_already_placed`, `cart_changed`, `quote_changed`, `pickup_unavailable`, `offer_expired`, `insufficient_stock`. Технические/C2/C8 ошибки откатывают всю внешнюю транзакцию.
   - **Разделение повтора и новых продаж:** `salesOpen = false` блокирует новые ключи (`403 store_restricted`), но НЕ блокирует повтор уже принятой квитанции.
   - `cmz_carts` переводится `open → converted` с инкрементом версии только на новом пути `ConfirmedCheckout`; прежний `Checkout::place`/`placeGroup` сохраняет совместимость отпечатков.

3. **Подписанный Outbox-обмен без дополнительных таблиц (`OutboxDispatcher` + `SignedExchange`):**
   - 7-польный канонический JSON `sales.order_placed` v1 (`source`, `eventId`, `type`, `version`, `testMode`, `scopeRef`, `orderId`).
   - HMAC-SHA256 по 9 строкам (`v1\n{keyId}\n{METHOD}\n{canonicalPath}\n{statusOrDash}\n{timestamp}\n{deliveryId}\n{attemptId}\n{bodySha256}`) с раздельными `sendSecret` и `replySecret`.
   - Попытка 1 → `POST`; попытка ≥ 2 → **строго подписанный `GET` сначала**, `POST` только при криптографически подписанном `404`.
   - CAS поверх `cmz_outbox_messages`: `FOR UPDATE SKIP LOCKED`, аренда 300 с, макс. 3 попытки, backoff 30 с/60 с, истекшая 3-я попытка → `available_at = 'infinity'` (`needs_review`). Порядок блокировок с `RotateRestoreEpoch`: `sys_installations → cmz_outbox_messages`.

4. **Upstream DDL-усиления ([UR-04](../specs/upstream-requests/UR-04-commerz.md)):**
   - Составной FK `(accepted_order_id, cart_id) -> cmz_orders(id, cart_id) MATCH SIMPLE`, частичный индекс по `expires_at` для prune непринятых оферт и триггер неизменяемости `cmz_checkout_offers_guard` (плюс проверка `cmz_cart_placements(mode='single')`).

## Последствия

- **Плюсы:** независимый тестируемый `FlexStore\Core`, доказанная атомарность и гонкоустойчивость `ConfirmedCheckout`, 0 лишних таблиц для outbox, совместимость CMS-сборки с полным отсутствием `Commerz`/`Store`.
- **Цена:** строгий мост `cms-bridge` и обязательный `StoreCoreIsolationArchTest` + 20-кратные гоночные тесты в [J08](../journeys/J08-flexstore-checkout-races-and-outbox.md).
