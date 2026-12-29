<?php

declare(strict_types=1);

namespace Tenant\Composition;

use Packman\Attributes\Api;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Composition\Compiler;
use Tenant\Internal\Composition\ServiceSlots;
use Tenant\Internal\Validation\ArraySnapshot;

#[Api(since: '1.0')]
final class CompositionBuilder
{
    /** @var list<ParticipantDeclaration> */
    private array $declarations = [];

    private bool $frozen = false;

    /** @var array<string, mixed> */
    private array $profiles;

    /** @var list<array{id: string, slot: string, spiVersion: int, service: object, capabilities: list<string>}> */
    private array $services;

    /**
     * @param  array<string, mixed>  $profiles
     * @param  list<array{id: string, slot: string, spiVersion: int, service: object, capabilities: list<string>}>  $services
     */
    public function __construct(array $profiles = [], array $services = [])
    {
        $this->profiles = ArraySnapshot::copy($profiles);
        $this->services = ArraySnapshot::copy($services);
    }

    public function register(ParticipantDeclaration $declaration): void
    {
        if ($this->frozen) {
            throw new TenantFailure('composition_frozen');
        }
        $this->declarations[] = $declaration;
    }

    /** @param list<string> $capabilities */
    public function registerService(
        string $id,
        string $slot,
        object $service,
        array $capabilities = [],
        int $spiVersion = 1,
    ): self {
        if ($this->frozen) {
            throw new TenantFailure('composition_frozen');
        }
        $this->services[] = [
            'id' => $id,
            'slot' => $slot,
            'spiVersion' => $spiVersion,
            'service' => $service,
            'capabilities' => ArraySnapshot::copy($capabilities),
        ];

        return $this;
    }

    /** @param list<string> $capabilities */
    public function registerExtension(
        string $id,
        string $type,
        int $version,
        ExtensionDecoder $decoder,
        array $capabilities = [],
    ): self {
        return $this->registerService(
            $id,
            ServiceSlots::extension($type, $version),
            $decoder,
            $capabilities,
        );
    }

    /**
     * @param  list<IsolationMode|string>  $modes
     * @param  list<CapabilityId|string>  $requiredCapabilities
     */
    public function registerProfile(
        string $id,
        int $version,
        array $modes,
        array $requiredCapabilities = [],
        ?string $bindingCapability = null,
    ): self {
        if ($this->frozen) {
            throw new TenantFailure('composition_frozen');
        }
        if (array_key_exists($id, $this->profiles)) {
            throw new TenantFailure('duplicate_implementation');
        }

        $normalizedModes = [];
        foreach (ArraySnapshot::copy($modes) as $key => $mode) {
            $normalizedModes[$key] = $mode instanceof IsolationMode ? $mode->value : $mode;
        }

        $profile = [
            'version' => $version,
            'modes' => $normalizedModes,
        ];

        if ($requiredCapabilities !== []) {
            $normalizedCapabilities = [];
            foreach (ArraySnapshot::copy($requiredCapabilities) as $key => $capability) {
                $normalizedCapabilities[$key] = $capability instanceof CapabilityId ? $capability->id : $capability;
            }
            $profile['requiredCapabilities'] = $normalizedCapabilities;
        }

        if ($bindingCapability !== null) {
            $profile['bindingCapability'] = $bindingCapability;
        }

        $this->profiles[$id] = $profile;

        return $this;
    }

    public function compile(): CompiledComposition
    {
        if ($this->frozen) {
            throw new TenantFailure('composition_frozen');
        }
        $this->frozen = true;

        return (new Compiler)->compile($this->declarations, $this->profiles, $this->services);
    }
}
