<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\SpaceSchema;
use Packman\Attributes\Internal;

/**
 * Guards of a self-referencing tree. PostgreSQL: a trigger rejecting a parent that would close a cycle (the CHECK
 * constraint of the step rejects a self-parent). MySQL, whose CHECK cannot name a column of a foreign key with a
 * referential action (parent_id ON DELETE SET NULL): BEFORE INSERT/UPDATE triggers rejecting a self-parent with the
 * message `<table>_parent_check_*`, as the pre-V1 migrations did. Part of the V1 steps and frozen with them: a later
 * change is a new step with its own copy (never edit this file after release).
 */
#[Internal]
final class CycleGuard
{
    public static function create(SpaceSchema $schema, string $logical): void
    {
        if ($schema->driver() === 'mysql') {
            self::createSelfParentGuard($schema, $logical);

            return;
        }

        if ($schema->driver() !== 'pgsql') {
            return;
        }

        $function = $schema->name($logical, 'cycle_guard');
        $trigger = $schema->name($logical, 'cycle_guard_trg');
        $table = $schema->wrapTable($logical);
        $lock = crc32($schema->table($logical)) & 0x7FFFFFFF;

        $schema->object(SpaceSchema::FUNCTION, $function, $logical, <<<SQL
CREATE OR REPLACE FUNCTION "{$function}"() RETURNS trigger AS \$guard\$
BEGIN
    IF NEW.parent_id IS NULL THEN
        RETURN NEW;
    END IF;

    PERFORM pg_advisory_xact_lock(5361, {$lock});

    IF EXISTS (
        WITH RECURSIVE ancestors AS (
            SELECT id, parent_id FROM {$table} WHERE id = NEW.parent_id
            UNION
            SELECT parent.id, parent.parent_id
            FROM {$table} AS parent
            JOIN ancestors ON parent.id = ancestors.parent_id
        )
        SELECT 1 FROM ancestors WHERE id = NEW.id
    ) THEN
        RAISE EXCEPTION 'A taxonomy parent would close a cycle' USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
\$guard\$ LANGUAGE plpgsql
SQL, "DROP FUNCTION IF EXISTS \"{$function}\"()");

        $schema->object(
            SpaceSchema::TRIGGER,
            $trigger,
            $logical,
            "CREATE TRIGGER \"{$trigger}\" BEFORE INSERT OR UPDATE OF parent_id ON {$table} FOR EACH ROW EXECUTE FUNCTION \"{$function}\"()",
            "DROP TRIGGER IF EXISTS \"{$trigger}\" ON {$table}",
        );
    }

    public static function drop(SpaceSchema $schema, string $logical): void
    {
        if ($schema->driver() === 'mysql') {
            foreach (['ins', 'upd'] as $event) {
                $trigger = $schema->name($logical, 'parent_check_'.$event);
                $schema->dropObject(SpaceSchema::TRIGGER, $trigger, $logical, "DROP TRIGGER IF EXISTS `{$trigger}`");
            }

            return;
        }

        if ($schema->driver() !== 'pgsql') {
            return;
        }

        $function = $schema->name($logical, 'cycle_guard');
        $trigger = $schema->name($logical, 'cycle_guard_trg');
        $schema->dropObject(SpaceSchema::TRIGGER, $trigger, $logical, "DROP TRIGGER IF EXISTS \"{$trigger}\" ON {$schema->wrapTable($logical)}");
        $schema->dropObject(SpaceSchema::FUNCTION, $function, $logical, "DROP FUNCTION IF EXISTS \"{$function}\"()");
    }

    private static function createSelfParentGuard(SpaceSchema $schema, string $logical): void
    {
        $table = $schema->wrapTable($logical);

        foreach (['ins' => 'INSERT', 'upd' => 'UPDATE'] as $suffix => $event) {
            $trigger = $schema->name($logical, 'parent_check_'.$suffix);
            $schema->object(
                SpaceSchema::TRIGGER,
                $trigger,
                $logical,
                "CREATE TRIGGER `{$trigger}` BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF NEW.parent_id IS NOT NULL AND NEW.parent_id = NEW.id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$trigger}'; END IF; END",
                "DROP TRIGGER IF EXISTS `{$trigger}`",
            );
        }
    }
}
