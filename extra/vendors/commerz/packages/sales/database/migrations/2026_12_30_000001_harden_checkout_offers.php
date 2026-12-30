<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Packman\Schema\Data\Compiler\ConstraintNames;

return new class extends CommerzMigration
{
    public function up(): void
    {
        if ($this->db()->getDriverName() !== 'pgsql') {
            return;
        }

        $offers = $this->table('checkout_offers');
        $orders = $this->table('orders');
        $placements = $this->table('cart_placements');

        $orderCartFk = ConstraintNames::shorten("{$offers}_order_cart_fk");
        $pruneIx = ConstraintNames::shorten("{$offers}_prune_ix");
        $guardFn = ConstraintNames::shorten("{$offers}_guard_fn");
        $guardTrg = ConstraintNames::shorten("{$offers}_guard");

        $this->db()->unprepared(<<<SQL
            ALTER TABLE "{$offers}"
                ADD CONSTRAINT "{$orderCartFk}"
                FOREIGN KEY (accepted_order_id, cart_id)
                REFERENCES "{$orders}" (id, cart_id)
                MATCH SIMPLE
                ON DELETE RESTRICT;

            CREATE INDEX IF NOT EXISTS "{$pruneIx}"
                ON "{$offers}" (expires_at)
                WHERE accepted_order_id IS NULL;

            CREATE OR REPLACE FUNCTION "{$guardFn}"() RETURNS trigger LANGUAGE plpgsql AS \$fn\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.accepted_order_id IS NOT NULL THEN
                        RAISE EXCEPTION 'Accepted checkout offer % cannot be deleted', OLD.id;
                    END IF;

                    RETURN OLD;
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.cart_id IS DISTINCT FROM OLD.cart_id
                    OR NEW.cart_version IS DISTINCT FROM OLD.cart_version
                    OR NEW.scope_ref IS DISTINCT FROM OLD.scope_ref
                    OR NEW.subject_ref IS DISTINCT FROM OLD.subject_ref
                    OR NEW.terms_version IS DISTINCT FROM OLD.terms_version
                    OR NEW.terms IS DISTINCT FROM OLD.terms
                    OR NEW.terms_hash IS DISTINCT FROM OLD.terms_hash
                    OR NEW.execution_refs IS DISTINCT FROM OLD.execution_refs
                    OR NEW.currency IS DISTINCT FROM OLD.currency
                    OR NEW.total_minor IS DISTINCT FROM OLD.total_minor
                    OR NEW.issued_at IS DISTINCT FROM OLD.issued_at
                    OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'Checkout offer % immutable snapshot columns cannot be updated', OLD.id;
                END IF;

                IF OLD.accepted_order_id IS NOT NULL OR OLD.accepted_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Accepted checkout offer % cannot be updated', OLD.id;
                END IF;

                IF NEW.accepted_order_id IS NULL OR NEW.accepted_at IS NULL THEN
                    RAISE EXCEPTION 'Checkout offer % update must accept offer with both accepted_order_id and accepted_at', OLD.id;
                END IF;

                IF NOT EXISTS (
                    SELECT 1
                    FROM "{$placements}"
                    WHERE cart_id = NEW.cart_id
                      AND mode = 'single'
                ) THEN
                    RAISE EXCEPTION 'Checkout offer % requires a single cart placement for cart %', OLD.id, NEW.cart_id;
                END IF;

                RETURN NEW;
            END
            \$fn\$;

            DROP TRIGGER IF EXISTS "{$guardTrg}" ON "{$offers}";
            CREATE TRIGGER "{$guardTrg}"
                BEFORE UPDATE OR DELETE ON "{$offers}"
                FOR EACH ROW EXECUTE FUNCTION "{$guardFn}"();
            SQL);
    }

    public function down(): void
    {
        if ($this->db()->getDriverName() !== 'pgsql') {
            return;
        }

        $offers = $this->table('checkout_offers');

        $orderCartFk = ConstraintNames::shorten("{$offers}_order_cart_fk");
        $pruneIx = ConstraintNames::shorten("{$offers}_prune_ix");
        $guardFn = ConstraintNames::shorten("{$offers}_guard_fn");
        $guardTrg = ConstraintNames::shorten("{$offers}_guard");

        $this->db()->unprepared(<<<SQL
            DROP TRIGGER IF EXISTS "{$guardTrg}" ON "{$offers}";
            DROP FUNCTION IF EXISTS "{$guardFn}"();
            DROP INDEX IF EXISTS "{$pruneIx}";
            ALTER TABLE "{$offers}" DROP CONSTRAINT IF EXISTS "{$orderCartFk}";
            SQL);
    }
};
