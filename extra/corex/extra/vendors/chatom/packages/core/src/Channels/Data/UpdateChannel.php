<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class UpdateChannel
{
    /**
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $extraData
     */
    public function __construct(
        public ChannelId $channel,
        public ActorRef $actor,
        public int $expectedRevision,
        public ?SpaceId $space = null,
        public ?string $name = null,
        public ?string $title = null,
        ?array $settings = null,
        ?array $extraData = null,
    ) {
        if ($expectedRevision < 1) {
            throw InvalidCommandException::field(self::class, 'expectedRevision', 'must be positive');
        }

        $this->settings = $settings === null ? null : ImmutableJson::object($settings);
        $this->extraData = $extraData === null ? null : ImmutableJson::object($extraData);
    }

    /** @var array<string, mixed>|null */
    public ?array $settings;

    /** @var array<string, mixed>|null */
    public ?array $extraData;
}
