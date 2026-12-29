# UR-04: `commerz` — 3 DDL-усиления таблицы `cmz_checkout_offers`

- **Upstream-репозиторий:** `/home/vostrikov/projects/packages/commerz` (текущий пин: `dea33caa`)
- **Статус:** Неблокирующая (логика уже реализована в upstream!)
- **Связанные фазы:** [P10](../../phases/P10.md)

## Что ALREADY реализовано в `commerz @ dea33caa` (проверено аудитом!)
- `Commerz\Sales\Checkout\Contracts\ConfirmedCheckout` (`quote`, `confirm`, `acceptedForOrder`).
- `Commerz\Sales\Checkout\Internal\{CheckoutOffers, ConfirmedOrderPlacement, ConfirmedRejection, TermsV1}`.
- `Commerz\Operations\Contracts\SaleTermsGuard` (PG 17 advisory lock `(1129142785, 1)`).
- Миграция `2026_12_17_000001_add_checkout_confirmation_support.php` с таблицей `cmz_checkout_offers`, `currency`, `total_minor`, `cmz_carts.last_quoted_*` и двумя частичными уникальными индексами (`WHERE accepted_order_id IS NOT NULL`).

## Точечный запрос в upstream (новая additive-миграция в `commerz/packages/sales`)

1. **Составной FK на заказ и корзину:**
   ```sql
   ALTER TABLE cmz_checkout_offers
     ADD CONSTRAINT cmz_checkout_offers_order_cart_fk
     FOREIGN KEY (accepted_order_id, cart_id)
     REFERENCES cmz_orders (id, cart_id)
     MATCH SIMPLE ON DELETE RESTRICT;
   ```
   *(Требует предварительного `UNIQUE (id, cart_id)` на `cmz_orders`, если ещё не объявлен.)*
2. **Частичный индекс для безопасной очистки непринятых просроченных оферт:**
   ```sql
   CREATE INDEX cmz_checkout_offers_prune_ix
     ON cmz_checkout_offers (expires_at)
     WHERE accepted_order_id IS NULL;
   ```
3. **Триггер неизменяемости `cmz_checkout_offers_guard`:**
   - Запрещает любые `UPDATE` колонок `terms`, `terms_hash`, `execution_refs`, `cart_id`, `cart_version`, `currency`, `total_minor`, `issued_at`, `expires_at`.
   - Разрешает ровно однократный переход `accepted_order_id`/`accepted_at` из `NULL` в не-`NULL` при наличии строки `cmz_cart_placements (cart_id, mode = 'single')`.
   - Запрещает `DELETE` принятой строки (`accepted_order_id IS NOT NULL`).

## Fallback в монорепо до выхода upstream-релиза
Инварианты проверяются на прикладном уровне в `ConfirmedOrderPlacement` и регрессионных тестах [J08](../../journeys/J08-flexstore-checkout-races-and-outbox.md) (`LegacyReplayTest`, `OfferImmutabilityTest`).

## Критерий закрытия
- Новая миграция в `commerz/packages/sales`, зелёный `ConfirmedPickupTest` на PG 17 и синхронизация `extra/manifest.json`.
