<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Packman\Attributes\Internal;

/** Structural proof of V1's zero-argument PL/pgSQL trigger functions and ordinary row triggers. */
#[Internal]
final class CatalogObjectDefinition
{
    /** @return array<string, mixed>|null */
    public static function function(string $sql): ?array
    {
        if (preg_match('/^\s*CREATE\s+(?:OR\s+REPLACE\s+)?FUNCTION\s+"?([a-z_][a-z0-9_]*)"?\s*\(\s*\)\s+RETURNS\s+trigger\s+AS\s+(\$[a-z_]*\$)(.*?)\2\s+LANGUAGE\s+plpgsql\s*;?\s*$/isD', $sql, $m) !== 1) {
            return null;
        }
        $body = SqlTokens::read($m[3]);

        if ($body === null) {
            return null;
        }

        return ['name' => $m[1], 'body' => $body];
    }

    /** @return array<string, mixed>|null */
    public static function trigger(string $sql, string $schema): ?array
    {
        $identifier = '(?:"[a-z_][a-z0-9_]*"|[a-z_][a-z0-9_]*)';
        $qualified = $identifier.'(?:\s*\.\s*'.$identifier.')?';

        // MySQL: one event per trigger and an inline body; information_schema.triggers reports the body alone.
        if (preg_match('/^\s*CREATE\s+TRIGGER\s+`([a-z_][a-z0-9_]*)`\s+(BEFORE|AFTER)\s+(INSERT|UPDATE|DELETE)\s+ON\s+`([a-z_][a-z0-9_]*)`\s+FOR\s+EACH\s+ROW\s+(.+?)\s*;?\s*$/isD', $sql, $m) === 1) {
            return self::mysqlTrigger($m[1], $m[2], $m[3], $m[4], $m[5]);
        }

        if (preg_match('/^\s*CREATE\s+TRIGGER\s+('.$identifier.')\s+(BEFORE|AFTER)\s+(INSERT|DELETE|UPDATE(?:\s+OF\s+'.$identifier.'(?:\s*,\s*'.$identifier.')*)?)(?:\s+OR\s+(INSERT|DELETE|UPDATE(?:\s+OF\s+'.$identifier.'(?:\s*,\s*'.$identifier.')*)?))?\s+ON\s+('.$qualified.')\s+FOR\s+EACH\s+ROW\s+EXECUTE\s+FUNCTION\s+('.$qualified.')\s*\(\s*\)\s*;?\s*$/iD', $sql, $m) !== 1) {
            return null;
        }
        $table = self::qualified($m[5], $schema);
        $function = self::qualified($m[6], $schema);

        if ($table === null || $function === null) {
            return null;
        }
        $events = [];
        $columns = [];
        foreach (array_filter([$m[3], $m[4]], static fn (string $event): bool => $event !== '' && $event !== '0') as $event) {
            $parts = preg_split('/\s+OF\s+/i', $event);

            if ($parts === false) {
                return null;
            }
            $events[] = strtolower($parts[0]);

            if (isset($parts[1])) {
                $columns = array_map(static fn (string $name): string => trim($name, " \t\n\r\""), explode(',', $parts[1]));
                sort($columns);
            }
        }
        sort($events);

        return ['name' => trim($m[1], '"'), 'timing' => strtolower($m[2]), 'events' => $events, 'columns' => $columns, 'table' => $table, 'function' => $function];
    }

    /**
     * The MySQL trigger as information_schema.triggers describes it, so the expected definition and the catalog row
     * compare equal: name, timing, the one event, the table and the body with its whitespace collapsed.
     *
     * @return array{name: string, timing: string, events: list<string>, columns: list<string>, table: string, body: string}
     */
    public static function mysqlTrigger(string $name, string $timing, string $event, string $table, string $body): array
    {
        return [
            'name' => $name,
            'timing' => strtolower($timing),
            'events' => [strtolower($event)],
            'columns' => [],
            'table' => $table,
            'body' => rtrim(trim((string) preg_replace('/\s+/', ' ', $body)), ';'),
        ];
    }

    private static function qualified(string $name, string $schema): ?string
    {
        $parts = array_map(static fn (string $part): string => trim($part, " \t\n\r\""), explode('.', $name));

        return count($parts) === 1 ? $parts[0] : ($parts[0] === $schema ? $parts[1] : null);
    }
}
