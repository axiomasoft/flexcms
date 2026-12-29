<?php

declare(strict_types=1);

namespace Chatom\Plugins\Data;

use Chatom\Messages\Contracts\MessageViewContributor;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MessageContributorDefinition
{
    /** @param class-string<MessageViewContributor> $handler
     * @param list<string> $fields Owned output fields, including those absent from a particular page. */
    public function __construct(
        public string $key,
        public string $handler,
        public array $fields,
    ) {
        if ($key === '' || trim($key) !== $key || strlen($key) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
