<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal\Services;

use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RegistryCapabilities implements Capabilities
{
    public function __construct(private CapabilityRegistry $capabilities) {}

    public function enabled(SpaceId $space, Capability|string $capability): bool
    {
        return $this->capabilities->forSpace($space->value)->allowsWrite($capability);
    }

    public function requireEnabled(SpaceId $space, Capability|string $capability): void
    {
        $this->capabilities->requireEnabled($space->value, $capability);
    }
}
