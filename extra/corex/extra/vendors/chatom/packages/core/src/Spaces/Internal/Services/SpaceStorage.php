<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Packman\Attributes\Internal;

/**
 * Compiled physical storage identity for one space. Connection plus the
 * channel tables is one boundary; an alias must match this exactly.
 */
#[Internal]
final readonly class SpaceStorage
{
    public function __construct(
        public string $connection,
        public string $channels,
        public string $members,
        public string $messages,
    ) {}

    public function fingerprint(): string
    {
        return implode("\0", [
            $this->connection,
            $this->channels,
            $this->members,
            $this->messages,
        ]);
    }
}
