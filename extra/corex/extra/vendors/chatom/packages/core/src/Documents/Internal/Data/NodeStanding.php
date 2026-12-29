<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Data;

use Packman\Attributes\Internal;

/**
 * How a stored extension node stands against the registry: `ok` (known and at the current version, or upgraded to it)
 * or `unknown` with a reason — `unregistered`, `future_version`, `invalid_version` or `upgrade_failed`. `version` and
 * `data` are the values to show: the upgraded ones when `upgraded`, the stored ones otherwise.
 *
 * @internal
 */
#[Internal]
final readonly class NodeStanding
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public string $status,
        public ?string $reason,
        public int $version,
        public array $data,
        public bool $upgraded = false,
    ) {}

    public function known(): bool
    {
        return $this->status === 'ok';
    }
}
