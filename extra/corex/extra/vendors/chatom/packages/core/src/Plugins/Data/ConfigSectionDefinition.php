<?php

declare(strict_types=1);

namespace Chatom\Plugins\Data;

use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigSection;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ConfigSectionDefinition
{
    /** @param class-string<ConfigSection> $handler */
    public function __construct(
        public string $key,
        public string $handler,
        public ?string $readKey = null,
    ) {
        if ($key === '' || trim($key) !== $key || strlen($key) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
