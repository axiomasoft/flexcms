<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Packman\Schema\Data\Compiler\ConstraintNames;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $carts = $this->table('carts');
        $placements = $this->table('cart_placements');
        $groups = $this->table('order_groups');
        $orders = $this->table('orders');
        $allocations = $this->table('order_group_allocations');
        $collections = $this->table('payment_collections');
        $legacyUnique = ConstraintNames::unique($orders, 'cart_id');
        $sync = $this->table('checkout_sync_allocation');

        $pPk = ConstraintNames::primary($placements);
        $pCartFk = ConstraintNames::foreign($placements, 'cart_id');
        $pModeCk = ConstraintNames::check($placements, 'mode');
        $pOrderUq = ConstraintNames::unique($placements, 'order_id');
        $pGroupUq = ConstraintNames::unique($placements, 'order_group_id');
        $pCartModeUq = ConstraintNames::unique($placements, ['cart_id', 'mode']);
        $pModeTargetCk = ConstraintNames::check($placements, 'mode_target');
        $pOrderCartFk = ConstraintNames::foreign($placements, ['order_id', 'cart_id']);
        $pGroupCartFk = ConstraintNames::foreign($placements, ['order_group_id', 'cart_id']);

        $gPk = ConstraintNames::primary($groups);
        $gCartUq = ConstraintNames::unique($groups, 'cart_id');
        $gCartFk = ConstraintNames::foreign($groups, 'cart_id');
        $gCurrencyCk = ConstraintNames::check($groups, 'currency');
        $gSubtotalCk = ConstraintNames::check($groups, 'subtotal');
        $gDiscountCk = ConstraintNames::check($groups, 'discount_total');
        $gDeliveryCk = ConstraintNames::check($groups, 'delivery_total');
        $gTaxCk = ConstraintNames::check($groups, 'tax_total');
        $gTotalCk = ConstraintNames::check($groups, 'total');
        $gStatusCk = ConstraintNames::check($groups, 'status');
        $gIdCartUq = ConstraintNames::unique($groups, ['id', 'cart_id']);
        $gCartModeFk = ConstraintNames::foreign($groups, ['cart_id', 'placement_mode']);

        $oGroupSellerCk = ConstraintNames::check($orders, 'group_seller_required');
        $oCartModeFk = ConstraintNames::foreign($orders, ['cart_id', 'placement_mode']);
        $oGroupCartFk = ConstraintNames::foreign($orders, ['order_group_id', 'cart_id']);
        $oIdCartUq = ConstraintNames::unique($orders, ['id', 'cart_id']);
        $oGroupSellerIdUq = ConstraintNames::unique($orders, ['order_group_id', 'seller_ref', 'id']);
        $oSingleCartUq = ConstraintNames::unique($orders, 'single_cart');
        $oGroupSellerUq = ConstraintNames::unique($orders, ['order_group_id', 'seller_ref']);

        $aPk = ConstraintNames::primary($allocations);
        $aGroupFk = ConstraintNames::foreign($allocations, 'order_group_id');
        $aOrderUq = ConstraintNames::unique($allocations, 'order_id');
        $aCurrencyCk = ConstraintNames::check($allocations, 'currency');
        $aSubtotalCk = ConstraintNames::check($allocations, 'subtotal');
        $aDiscountCk = ConstraintNames::check($allocations, 'discount');
        $aDeliveryCk = ConstraintNames::check($allocations, 'delivery');
        $aTaxCk = ConstraintNames::check($allocations, 'tax');
        $aTotalCk = ConstraintNames::check($allocations, 'total');
        $aStatusCk = ConstraintNames::check($allocations, 'status');
        $aCapturedCk = ConstraintNames::check($allocations, 'captured');
        $aRefundedCk = ConstraintNames::check($allocations, 'refunded');
        $aGroupSellerUq = ConstraintNames::unique($allocations, ['order_group_id', 'seller_ref']);
        $aGroupSellerOrderFk = ConstraintNames::foreign($allocations, ['order_group_id', 'seller_ref', 'order_id']);

        $this->db()->unprepared(<<<SQL
            LOCK TABLE "$orders" IN ACCESS EXCLUSIVE MODE;
            CREATE TABLE "$placements" (
                cart_id uuid CONSTRAINT "$pPk" PRIMARY KEY CONSTRAINT "$pCartFk" REFERENCES "$carts"(id) ON DELETE RESTRICT,
                mode text NOT NULL CONSTRAINT "$pModeCk" CHECK (mode IN ('single','group')),
                order_id uuid CONSTRAINT "$pOrderUq" UNIQUE,
                order_group_id uuid CONSTRAINT "$pGroupUq" UNIQUE,
                created_at timestamptz(6) NOT NULL,
                CONSTRAINT "$pCartModeUq" UNIQUE (cart_id, mode),
                CONSTRAINT "$pModeTargetCk" CHECK ((mode = 'single' AND order_id IS NOT NULL AND order_group_id IS NULL)
                    OR (mode = 'group' AND order_group_id IS NOT NULL AND order_id IS NULL))
            );
            INSERT INTO "$placements" (cart_id, mode, order_id, created_at)
                SELECT cart_id, 'single', id, placed_at FROM "$orders";
            CREATE TABLE "$groups" (
                id uuid CONSTRAINT "$gPk" PRIMARY KEY,
                cart_id uuid NOT NULL CONSTRAINT "$gCartUq" UNIQUE CONSTRAINT "$gCartFk" REFERENCES "$carts"(id) ON DELETE RESTRICT,
                placement_mode text GENERATED ALWAYS AS ('group') STORED,
                store_id uuid NOT NULL,
                channel_id uuid NOT NULL,
                customer_ref text,
                currency char(3) NOT NULL CONSTRAINT "$gCurrencyCk" CHECK (currency ~ '^[A-Z]{3}$'),
                subtotal_minor bigint NOT NULL CONSTRAINT "$gSubtotalCk" CHECK (subtotal_minor >= 0),
                discount_total_minor bigint NOT NULL CONSTRAINT "$gDiscountCk" CHECK (discount_total_minor >= 0),
                delivery_total_minor bigint NOT NULL CONSTRAINT "$gDeliveryCk" CHECK (delivery_total_minor >= 0),
                tax_total_minor bigint NOT NULL CONSTRAINT "$gTaxCk" CHECK (tax_total_minor >= 0),
                total_minor bigint NOT NULL CONSTRAINT "$gTotalCk" CHECK (total_minor >= 0),
                quote_fingerprint char(64) NOT NULL,
                status varchar(32) NOT NULL CONSTRAINT "$gStatusCk" CHECK (status IN ('placed','partially_completed','completed','cancelled')),
                placed_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT "$gIdCartUq" UNIQUE (id, cart_id),
                CONSTRAINT "$gCartModeFk" FOREIGN KEY (cart_id, placement_mode) REFERENCES "$placements"(cart_id, mode) ON DELETE RESTRICT
            );
            ALTER TABLE "$orders"
                DROP CONSTRAINT "$legacyUnique",
                ADD COLUMN order_group_id uuid DEFAULT
                    ((nullif(current_setting('commerz.checkout_child', true), '')::jsonb ->> 'group')::uuid),
                ADD COLUMN seller_ref text DEFAULT
                    (nullif(current_setting('commerz.checkout_child', true), '')::jsonb ->> 'seller'),
                ADD COLUMN placement_mode text GENERATED ALWAYS AS
                    (CASE WHEN order_group_id IS NULL THEN 'single' ELSE 'group' END) STORED,
                ADD CONSTRAINT "$oGroupSellerCk" CHECK (order_group_id IS NULL OR (seller_ref IS NOT NULL AND btrim(seller_ref) <> '')),
                ADD CONSTRAINT "$oCartModeFk" FOREIGN KEY (cart_id, placement_mode) REFERENCES "$placements"(cart_id, mode) ON DELETE RESTRICT,
                ADD CONSTRAINT "$oGroupCartFk" FOREIGN KEY (order_group_id, cart_id) REFERENCES "$groups"(id, cart_id) ON DELETE RESTRICT,
                ADD CONSTRAINT "$oIdCartUq" UNIQUE (id, cart_id),
                ADD CONSTRAINT "$oGroupSellerIdUq" UNIQUE (order_group_id, seller_ref, id);
            CREATE UNIQUE INDEX "$oSingleCartUq" ON "$orders"(cart_id) WHERE order_group_id IS NULL;
            CREATE UNIQUE INDEX "$oGroupSellerUq" ON "$orders"(order_group_id, seller_ref) WHERE order_group_id IS NOT NULL;
            ALTER TABLE "$placements"
                ADD CONSTRAINT "$pOrderCartFk" FOREIGN KEY (order_id, cart_id)
                    REFERENCES "$orders"(id, cart_id) ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED,
                ADD CONSTRAINT "$pGroupCartFk" FOREIGN KEY (order_group_id, cart_id)
                    REFERENCES "$groups"(id, cart_id) ON DELETE NO ACTION DEFERRABLE INITIALLY DEFERRED;
            CREATE TABLE "$allocations" (
                id uuid CONSTRAINT "$aPk" PRIMARY KEY,
                order_group_id uuid NOT NULL CONSTRAINT "$aGroupFk" REFERENCES "$groups"(id) ON DELETE RESTRICT,
                order_id uuid NOT NULL CONSTRAINT "$aOrderUq" UNIQUE,
                seller_ref text NOT NULL,
                currency char(3) NOT NULL CONSTRAINT "$aCurrencyCk" CHECK (currency ~ '^[A-Z]{3}$'),
                subtotal_minor bigint NOT NULL CONSTRAINT "$aSubtotalCk" CHECK (subtotal_minor >= 0),
                discount_minor bigint NOT NULL CONSTRAINT "$aDiscountCk" CHECK (discount_minor >= 0),
                delivery_minor bigint NOT NULL CONSTRAINT "$aDeliveryCk" CHECK (delivery_minor >= 0),
                tax_minor bigint NOT NULL CONSTRAINT "$aTaxCk" CHECK (tax_minor >= 0),
                total_minor bigint NOT NULL CONSTRAINT "$aTotalCk" CHECK (total_minor >= 0),
                status varchar(16) NOT NULL DEFAULT 'placed' CONSTRAINT "$aStatusCk" CHECK (status IN ('placed','completed','cancelled')),
                captured_minor bigint NOT NULL DEFAULT 0 CONSTRAINT "$aCapturedCk" CHECK (captured_minor >= 0),
                refunded_minor bigint NOT NULL DEFAULT 0 CONSTRAINT "$aRefundedCk" CHECK (refunded_minor BETWEEN 0 AND captured_minor),
                created_at timestamptz(6) NOT NULL,
                updated_at timestamptz(6) NOT NULL,
                CONSTRAINT "$aGroupSellerUq" UNIQUE (order_group_id, seller_ref),
                CONSTRAINT "$aGroupSellerOrderFk" FOREIGN KEY (order_group_id, seller_ref, order_id)
                    REFERENCES "$orders"(order_group_id, seller_ref, id) ON DELETE RESTRICT
            );
            CREATE OR REPLACE FUNCTION "$sync"() RETURNS trigger LANGUAGE plpgsql AS \$fn\$
            BEGIN
                IF TG_TABLE_NAME = '$collections' THEN
                    UPDATE "$allocations" SET captured_minor = captured_minor + (NEW.captured_minor - OLD.captured_minor),
                        updated_at = NEW.updated_at WHERE order_id = NEW.order_id;
                ELSE
                    UPDATE "$allocations" SET captured_minor = captured_minor + (NEW.captured_minor - OLD.captured_minor),
                        refunded_minor = NEW.refunded_minor, status = NEW.state, updated_at = NEW.updated_at WHERE order_id = NEW.id;
                    IF NEW.state <> OLD.state THEN
                        PERFORM 1 FROM "$groups" WHERE id = NEW.order_group_id FOR UPDATE;
                        UPDATE "$groups" SET updated_at = NEW.updated_at, status = (
                            SELECT CASE WHEN bool_and(state = 'cancelled') THEN 'cancelled'
                                WHEN bool_and(state IN ('completed','cancelled')) THEN 'completed'
                                WHEN bool_or(state = 'completed') THEN 'partially_completed' ELSE 'placed' END
                            FROM "$orders" WHERE order_group_id = NEW.order_group_id
                        ) WHERE id = NEW.order_group_id;
                    END IF;
                END IF;
                RETURN NEW;
            END
            \$fn\$;
            CREATE TRIGGER sync_checkout_allocation AFTER UPDATE OF captured_minor, refunded_minor, state ON "$orders"
                FOR EACH ROW WHEN (NEW.order_group_id IS NOT NULL) EXECUTE FUNCTION "$sync"();
            CREATE TRIGGER sync_checkout_allocation AFTER UPDATE OF captured_minor ON "$collections"
                FOR EACH ROW WHEN (NEW.order_id IS NOT NULL AND NEW.captured_minor <> OLD.captured_minor)
                EXECUTE FUNCTION "$sync"();
            SQL);
    }

    public function down(): void
    {
        $groups = $this->table('order_groups');
        $placements = $this->table('cart_placements');
        $orders = $this->table('orders');
        $legacyUnique = ConstraintNames::unique($orders, 'cart_id');
        $pOrderCartFk = ConstraintNames::foreign($placements, ['order_id', 'cart_id']);
        $pGroupCartFk = ConstraintNames::foreign($placements, ['order_group_id', 'cart_id']);
        $oSingleCartUq = ConstraintNames::unique($orders, 'single_cart');
        $oIdCartUq = ConstraintNames::unique($orders, ['id', 'cart_id']);

        if ($this->db()->table($groups)->exists()) {
            throw new RuntimeException('Grouped orders cannot be represented by the single-order schema.');
        }

        $this->db()->unprepared(<<<SQL
            DROP TRIGGER sync_checkout_allocation ON "{$this->table('payment_collections')}";
            DROP TRIGGER sync_checkout_allocation ON "$orders";
            DROP FUNCTION IF EXISTS "{$this->table('checkout_sync_allocation')}"();
            DROP TABLE "{$this->table('order_group_allocations')}";
            ALTER TABLE "$placements" DROP CONSTRAINT "$pOrderCartFk", DROP CONSTRAINT "$pGroupCartFk";
            DROP INDEX "$oSingleCartUq";
            ALTER TABLE "$orders" DROP COLUMN placement_mode, DROP COLUMN order_group_id, DROP COLUMN seller_ref,
                DROP CONSTRAINT "$oIdCartUq", ADD CONSTRAINT "$legacyUnique" UNIQUE (cart_id);
            DROP TABLE "$groups";
            DROP TABLE "$placements";
            SQL);
    }
};
