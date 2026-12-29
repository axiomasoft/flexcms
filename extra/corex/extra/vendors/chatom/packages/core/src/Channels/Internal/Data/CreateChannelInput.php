<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
/**
 * Command describing a channel to create. The channel type is a key into the
 * channel-type registry (kept as a string, not an enum).
 */
use Packman\Attributes\Internal;

#[Internal]
final readonly class CreateChannelInput implements OperationCommand
{
    /**
     * @param  list<ActorRef>  $memberIds
     * @param  array<string, mixed>  $extraData
     * @param  array<string, mixed>  $settings  overrides on top of the channel-type definition
     */
    public function __construct(
        public string $type,
        public ActorRef $createdBy,
        public ?string $space = null,
        public ?string $name = null,
        public ?string $title = null,
        public array $memberIds = [],
        public array $extraData = [],
        public array $settings = [],
    ) {}

    public function targetSpace(): ?string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->createdBy, 'channel_type' => $this->type];
    }
}
