<?php

declare(strict_types=1);

namespace Flex\Sdk\ValueObjects;

use InvalidArgumentException;
use NoDiscard;
use Stringable;

/** A canonical RFC 9562 identifier. Hosts mint identifiers and the SDK only validates them. */
final readonly class UuidV7 implements Stringable
{
    public const string PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';

    private function __construct(public string $value) {}

    #[NoDiscard]
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    #[NoDiscard]
    public static function fromString(string $value): self
    {
        if (! self::isValid($value)) {
            throw new InvalidArgumentException('Expected a canonical lowercase UUIDv7.');
        }

        return new self($value);
    }

    #[NoDiscard]
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    #[NoDiscard]
    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
