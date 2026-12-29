<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Messages\Data\MessageReadLockScope;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Owner-adapter persistence input carrying the node definition's reference SPI policy. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NodeStateWrite
{
    /** @var array<string, mixed> */
    public array $data;

    /** @param array<string, mixed> $data */
    public function __construct(
        public NodeStateKey $key, public ChannelId $channel, public int $version, array $data,
        public ReferencePolicy $reference, public ?string $sourceType, public ?string $sourceId,
        public MessageReadLockScope $locks,
    ) {
        if ($version < 1) {
            throw new InvalidArgumentException('Node version must be positive.');
        }
        $this->data = ImmutableJson::object($data);
    }
}
