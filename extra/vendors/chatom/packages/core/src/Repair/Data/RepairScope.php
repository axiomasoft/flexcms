<?php

declare(strict_types=1);

namespace Chatom\Repair\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Repair\Contracts\Projection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Finite space + projection + id range. Apply is refused when ids are empty.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class RepairScope
{
    /**
     * @param  list<string>  $ids
     */
    public function __construct(
        public string $spaceId,
        public Projection $projection,
        public array $ids,
        public ActorRef $actor,
        public ?string $checkpoint = null,
        public ?string $expectedDigest = null,
    ) {}

    /**
     * @return list<string>
     */
    public function canonicalIds(): array
    {
        return array_values(array_unique(array_filter(
            $this->ids,
            static fn (string $id): bool => $id !== '',
        )));
    }

    /**
     * @return list<string>
     */
    public function remainingIds(): array
    {
        $ids = $this->canonicalIds();

        if ($this->checkpoint === null || $this->checkpoint === '') {
            return $ids;
        }

        $offset = array_search($this->checkpoint, $ids, true);

        if ($offset === false) {
            return $ids;
        }

        return array_slice($ids, $offset + 1);
    }
}
