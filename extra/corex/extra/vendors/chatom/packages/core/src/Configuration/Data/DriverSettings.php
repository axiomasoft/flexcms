<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DriverSettings
{
    public function __construct(
        public string $broadcast,
        public string $storage,
        public string $push,
        public string $search,
        public string $presence,
    ) {}

    public function for(string $type): string
    {
        return match ($type) {
            'broadcast' => $this->broadcast,
            'storage' => $this->storage,
            'push' => $this->push,
            'search' => $this->search,
            'presence' => $this->presence,
            default => throw new InvalidArgumentException("Unknown chatom driver type [{$type}]."),
        };
    }
}
