<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal\Services;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Packman\Attributes\Internal;

/**
 * Immutable capability map for one compiled space id, keyed by core Capability value or plugin capability id.
 *
 * @phpstan-type CapabilityMap array<string, CapabilityState>
 */
#[Internal]
final readonly class SpaceCapabilities
{
    /**
     * @param  CapabilityMap  $states
     */
    public function __construct(
        public string $spaceId,
        private array $states,
    ) {}

    public function state(Capability|string $capability): CapabilityState
    {
        return $this->states[$capability instanceof Capability ? $capability->value : $capability] ?? CapabilityState::Absent;
    }

    public function allowsRead(Capability|string $capability): bool
    {
        return $this->state($capability)->allowsRead();
    }

    public function allowsWrite(Capability|string $capability): bool
    {
        return $this->state($capability)->allowsWrite();
    }

    /**
     * @return CapabilityMap
     */
    public function all(): array
    {
        return $this->states;
    }
}
