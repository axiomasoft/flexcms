<?php

declare(strict_types=1);

namespace Chatom\Plugins\Data;

use Chatom\Spaces\ChatSpaceProvider;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SpaceDefinition
{
    /** @param class-string<ChatSpaceProvider> $handler
     * @param  class-string|null  $settingsClass  Compiled settings supplying a configurable final ID.
     */
    public function __construct(
        public string $id,
        public string $handler,
        public ?string $settingsClass = null,
        public ?string $settingsProperty = null,
    ) {
        if ($id === '' || trim($id) !== $id || strlen($id) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
