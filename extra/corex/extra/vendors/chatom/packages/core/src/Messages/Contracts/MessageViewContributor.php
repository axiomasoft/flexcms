<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessageViewContributor
{
    public function key(): string;

    /** @param list<MessageSnapshot> $messages
     * @return array<string, array<string, mixed>> Message ID => owned fields.
     */
    public function hydrate(SpaceId $space, array $messages): array;
}
