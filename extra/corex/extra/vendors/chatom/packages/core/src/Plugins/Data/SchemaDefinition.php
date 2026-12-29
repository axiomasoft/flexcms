<?php

declare(strict_types=1);

namespace Chatom\Plugins\Data;

use Chatom\Schema\Contracts\SchemaComponent;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SchemaDefinition
{
    /** @param class-string<SchemaComponent> $handler */
    public function __construct(
        public string $id,
        public string $handler,
    ) {
        if ($id === '' || trim($id) !== $id || strlen($id) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
