<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Capabilities\Internal\Services\SpaceCapabilities;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Packman\Attributes\Internal;

/**
 * Compiled capability posture for every space in the current generation.
 */
#[Internal]
final readonly class CapabilityRegistry
{
    /**
     * @param  array<string, SpaceCapabilities>  $spaces
     */
    public function __construct(
        private array $spaces,
    ) {}

    public function forSpace(?string $spaceId): SpaceCapabilities
    {
        $id = $spaceId ?? 'default';

        if (array_key_exists($id, $this->spaces)) {
            return $this->spaces[$id];
        }

        if (array_key_exists('default', $this->spaces)) {
            return $this->spaces['default'];
        }

        throw InvalidConfigurationException::forMessage("Unknown space [{$id}] for capability lookup.");
    }

    /**
     * @return array<string, SpaceCapabilities>
     */
    public function all(): array
    {
        return $this->spaces;
    }

    /**
     * Fail closed when a caller asks to use a capability that this generation
     * does not offer. Disabled features keep their specific exceptions at the
     * owning service; Absent/Misconfigured never become a missing-class or
     * accidental query failure.
     */
    public function requireEnabled(string $spaceId, Capability|string $capability): void
    {
        $state = $this->forSpace($spaceId)->state($capability);

        if ($state->allowsWrite()) {
            return;
        }

        throw new CapabilityAbsentException(capability: $capability, state: $state);
    }
}
