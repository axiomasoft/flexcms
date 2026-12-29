<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Illuminate\Database\UniqueConstraintViolationException;
use Packman\Attributes\Internal;

/** Column names from a SQLite unique-constraint message. Other drivers return an empty list. */
#[Internal]
final class SqliteUniqueColumns
{
    /**
     * @return list<string>
     */
    public static function from(UniqueConstraintViolationException $exception): array
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        if (preg_match('#UNIQUE constraint failed: (.+?)(?:\s+\(Connection:|$)#is', $message, $matches) !== 1) {
            return [];
        }

        return array_map(
            static function (string $column): string {
                $parts = explode('.', trim($column));

                return trim($parts[count($parts) - 1]);
            },
            explode(',', $matches[1]),
        );
    }
}
