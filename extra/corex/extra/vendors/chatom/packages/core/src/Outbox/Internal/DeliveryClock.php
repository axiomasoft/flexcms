<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use LogicException;
use Packman\Attributes\Internal;
use stdClass;

/** Owning database UTC clock, second precision (the SpaceSchema::time contract). */
#[Internal]
final class DeliveryClock
{
    public static function now(Connection $connection): Expression
    {
        return $connection->raw(self::sql($connection));
    }

    /** @return literal-string */
    public static function sql(Connection $connection): string
    {
        return match ($connection->getDriverName()) {
            'pgsql' => "date_trunc('second', clock_timestamp() AT TIME ZONE 'UTC')",
            'mysql' => 'UTC_TIMESTAMP()',
            default => "strftime('%Y-%m-%d %H:%M:%S', 'now')",
        };
    }

    public static function offset(Connection $connection, int $seconds): string
    {
        return self::read($connection)->modify(($seconds >= 0 ? '+' : '').$seconds.' seconds')->format('Y-m-d H:i:s');
    }

    public static function read(Connection $connection): DateTimeImmutable
    {
        $row = $connection->selectOne(match ($connection->getDriverName()) {
            'pgsql' => "SELECT date_trunc('second', clock_timestamp() AT TIME ZONE 'UTC') as clock",
            'mysql' => 'SELECT UTC_TIMESTAMP() as clock',
            default => "SELECT strftime('%Y-%m-%d %H:%M:%S', 'now') as clock",
        });

        if (! $row instanceof stdClass) {
            throw new LogicException('DELIVERY_DB_CLOCK_UNAVAILABLE');
        }

        return new DateTimeImmutable(Values::string($row->clock), new DateTimeZone('UTC'));
    }
}
