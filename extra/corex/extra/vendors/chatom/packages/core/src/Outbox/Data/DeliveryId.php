<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Stringable;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DeliveryId implements Stringable
{
    private function __construct(public string $value) {}

    public static function from(string $value): self
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) !== 1) {
            throw new InvalidArgumentException('DELIVERY_ID_INVALID');
        }

        return new self($value);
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
