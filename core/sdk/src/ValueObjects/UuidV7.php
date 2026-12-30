<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\ValueObjects;

use InvalidArgumentException;
use Stringable;

/**
 * RFC 9562 UUID version 7 identifier in canonical lowercase hyphenated form.
 *
 * Pure value object: no clock reads, no randomness, no generation. Identifiers are minted
 * by the host runtime and only validated here.
 */
final readonly class UuidV7 implements Stringable
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException when the value is not a canonical lowercase UUIDv7
     */
    #[\NoDiscard]
    public static function fromString(string $value): self
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('UuidV7 must be a canonical lowercase RFC 9562 version 7 UUID.');
        }

        return new self($value);
    }

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    #[\NoDiscard]
    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
