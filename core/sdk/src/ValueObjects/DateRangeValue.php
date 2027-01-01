<?php

declare(strict_types=1);

namespace Flex\Sdk\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use NoDiscard;

/** Inclusive interval. A calendar date denotes midnight UTC, while timestamps must carry an offset. */
final readonly class DateRangeValue
{
    private const string BOUND = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}(?:T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9]))?\z/D';

    private DateTimeImmutable $start;

    private DateTimeImmutable $end;

    public function __construct(public string $startIso, public string $endIso)
    {
        $this->start = self::parse($startIso);
        $this->end = self::parse($endIso);

        if ($this->start > $this->end) {
            throw new InvalidArgumentException('The beginning of a date range must precede or equal its end.');
        }
    }

    #[NoDiscard]
    public function start(): DateTimeImmutable
    {
        return $this->start;
    }

    #[NoDiscard]
    public function end(): DateTimeImmutable
    {
        return $this->end;
    }

    #[NoDiscard]
    public function containsIso(string $iso): bool
    {
        $point = self::parse($iso);

        return $point >= $this->start && $point <= $this->end;
    }

    private static function parse(string $value): DateTimeImmutable
    {
        if (preg_match(self::BOUND, $value) !== 1) {
            throw new InvalidArgumentException('Expected an ISO date or a timestamp with an explicit UTC offset.');
        }

        // Reset every omitted field so parsing cannot use the host clock or local timezone.
        $format = strlen($value) === 10 ? '!Y-m-d' : '!'.DateTimeInterface::ATOM;
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid calendar date.');
        }

        return $date;
    }
}
