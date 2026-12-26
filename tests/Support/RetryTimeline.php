<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Test clocks only: never changes the row, database session clock, or PHP clock. */
final class RetryTimeline
{
    public static function databaseNow(): DateTimeImmutable
    {
        $row = DB::selectOne("SELECT clock_timestamp() AT TIME ZONE 'UTC' AS utc_now");

        return self::ceilSecond(new DateTimeImmutable((string) $row->utc_now, new DateTimeZone('UTC')));
    }

    public static function forEvent(string $eventId, ?DateTimeImmutable $minimum = null): DateTimeImmutable
    {
        $available = DB::table('cmz_outbox_messages')->where('event_id', $eventId)->value('available_at');
        if (! is_string($available) || $available === '' || $available === 'infinity') {
            throw new RuntimeException('Retry timeline requires a finite, persisted event: '.$eventId);
        }
        $ready = new DateTimeImmutable($available, new DateTimeZone('UTC'));
        $now = self::databaseNow();
        $latest = max($ready, $now, $minimum ?? $now);

        return self::ceilSecond($latest);
    }

    private static function ceilSecond(DateTimeImmutable $time): DateTimeImmutable
    {
        $utc = $time->setTimezone(new DateTimeZone('UTC'));
        $second = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'));

        return $utc->format('u') === '000000' ? $second : $second->modify('+1 second');
    }
}
