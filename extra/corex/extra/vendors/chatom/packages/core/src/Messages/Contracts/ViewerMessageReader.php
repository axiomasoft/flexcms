<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ViewerMessageReader
{
    /** @return Page<MessageView> */
    public function history(ViewerMessageHistory $query): Page;

    /**
     * Trusted classification, never a display authorization.
     *
     * @param  list<MessageReferenceId>  $references
     * @return array<string, MessageReadVisibility>
     */
    public function visibilityOf(SpaceId $space, ActorRef $viewer, array $references): array;
}
