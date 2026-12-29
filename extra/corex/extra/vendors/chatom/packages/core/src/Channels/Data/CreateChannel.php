<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class CreateChannel
{
    /**
     * @param  list<ActorRef>  $members
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $extraData
     */
    public function __construct(
        public string $type,
        public ActorRef $createdBy,
        public ?SpaceId $space = null,
        public ?string $name = null,
        public ?string $title = null,
        public array $members = [],
        array $settings = [],
        array $extraData = [],
    ) {
        if ($type === '' || strlen($type) > 64) {
            throw InvalidCommandException::field(self::class, 'type', 'must be 1..64 bytes');
        }

        foreach ($members as $member) {
            $this->assertMember($member);
        }

        $this->settings = ImmutableJson::object($settings);
        $this->extraData = ImmutableJson::object($extraData);
    }

    /** @var array<string, mixed> */
    public array $settings;

    /** @var array<string, mixed> */
    public array $extraData;

    private function assertMember(mixed $member): void
    {
        if (! $member instanceof ActorRef) {
            throw InvalidCommandException::field(self::class, 'members', 'must contain ActorRef values');
        }
    }
}
