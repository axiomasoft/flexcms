<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Local intent only: never constructs a destination adapter. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SearchProjectionWriter
{
    public function definition(): ?SearchProjectionDefinition;

    public function channelPolicy(SpaceId $space, string $channel): ?string;

    public function generation(): int;

    /** @param array<string, mixed> $payload Complete immutable, explicitly selected document and source watermark. */
    public function stage(SpaceId $space, string $sourceId, array $payload): void;
}
