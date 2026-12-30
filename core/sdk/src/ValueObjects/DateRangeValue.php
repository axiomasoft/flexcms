<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Closed date or date-time range expressed as ISO 8601 strings (`Y-m-d` or RFC 3339 / ATOM).
 *
 * Date-only bounds are interpreted as midnight UTC. The invariant `start <= end` is enforced.
 * No clock is ever consulted.
 */
final readonly class DateRangeValue
{
    private const string DATE_ONLY_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D';

    private const string ATOM_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])$/D';

    /**
     * @throws InvalidArgumentException when a bound is malformed or the range is inverted
     */
    public function __construct(
        public string $startIso,
        public string $endIso,
    ) {
        $start = self::parse($startIso, 'startIso');
        $end = self::parse($endIso, 'endIso');

        if ($start > $end) {
            throw new InvalidArgumentException('DateRangeValue requires startIso <= endIso.');
        }
    }

    #[\NoDiscard]
    public function start(): DateTimeImmutable
    {
        return self::parse($this->startIso, 'startIso');
    }

    #[\NoDiscard]
    public function end(): DateTimeImmutable
    {
        return self::parse($this->endIso, 'endIso');
    }

    #[\NoDiscard]
    public function containsIso(string $iso): bool
    {
        $point = self::parse($iso, 'iso');

        return $point >= $this->start() && $point <= $this->end();
    }

    private static function parse(string $value, string $field): DateTimeImmutable
    {
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException(sprintf(
                'DateRangeValue %s must not contain NUL bytes.',
                $field,
            ));
        }

        $utc = new DateTimeZone('UTC');

        if (preg_match(self::DATE_ONLY_PATTERN, $value) === 1) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $parsed->format('Y-m-d') === $value) {
                return $parsed;
            }
        } elseif (preg_match(self::ATOM_PATTERN, $value) === 1) {
            $parsed = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            $expectedAtom = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
            if ($parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $parsed->format(DateTimeInterface::ATOM) === $expectedAtom) {
                return $parsed;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'DateRangeValue %s must be an ISO 8601 date (Y-m-d) or an RFC 3339 date-time.',
            $field,
        ));
    }
}
