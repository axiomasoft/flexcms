<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Errors\Exceptions\InvalidCommandException;
use Packman\Attributes\Api;
use Stringable;

#[Api(since: '1.0')]
final readonly class MessageId implements Stringable
{
    private function __construct(public string $value) {}

    public static function from(string|int $value): self
    {
        $value = (string) $value;

        if ($value === '' || strlen($value) > 64 || trim($value) !== $value) {
            throw InvalidCommandException::field(self::class, 'value', 'must be 1..64 bytes without surrounding whitespace');
        }

        return new self(value: $value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
