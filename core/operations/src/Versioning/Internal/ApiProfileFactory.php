<?php

declare(strict_types=1);

namespace Flex\Operations\Versioning\Internal;

use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\Versioning\Contracts\ApiProfiles;
use Flex\Operations\Versioning\Data\ApiProfile;
use Flex\Operations\Versioning\Data\CapabilityDescriptor;
use Flex\Operations\Versioning\Data\DeprecationDescriptor;
use Flex\Operations\Versioning\Data\EffectiveCapability;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Errors\Enums\UnavailabilityReason;

/** Builds one sorted code profile. Tenant activation is resolved separately. */
#[Internal]
final class ApiProfileFactory implements ApiProfiles
{
    private ?ApiProfile $profile = null;

    public function __construct(
        private readonly OperationRegistry $registry,
        private readonly ApiOptions $options,
    ) {}

    public function make(): ApiProfile
    {
        if ($this->profile !== null) {
            return $this->profile;
        }

        // Dispatch, OpenAPI and discovery must describe the very same objects.
        // Sorting this copy leaves literal-first HTTP routing order intact.
        $options = $this->options;
        $operations = $this->registry->all($options->defaultMajor);
        usort($operations, static fn (Operation $left, Operation $right): int => strcmp($left->id, $right->id));

        return $this->profile = new ApiProfile(
            options: $options,
            operations: $operations,
            capabilities: $this->capabilities(operations: $operations, options: $options),
            deprecations: $this->deprecations($operations),
            registryFingerprint: $this->registry->fingerprint(),
        );
    }

    /**
     * Live view. Activation changes this result and never the profile fingerprint.
     *
     * @param  array<string, bool>  $moduleAvailable
     * @param  list<string>|null  $knownIds  null skips the caller filter
     * @param  list<string>  $deniedIds
     * @return list<EffectiveCapability>
     */
    public function effective(
        ApiProfile $profile,
        array $moduleAvailable,
        ?array $knownIds = null,
        array $deniedIds = [],
    ): array {
        $resolved = [];

        foreach ($profile->capabilities as $capability) {
            if ($knownIds !== null && ! in_array($capability->id, $knownIds, true)) {
                continue;
            }

            $owners = $this->owners(profile: $profile, capability: $capability);
            $available = $owners !== [] && ! in_array(false, array_map(
                static fn (string $module) => $moduleAvailable[$module] ?? false,
                $owners,
            ), true);
            $supported = $this->supported(profile: $profile, capability: $capability);
            $reason = null;
            $enabled = $available && $supported && ! in_array($capability->id, $deniedIds, true);

            if (! $available) {
                $reason = UnavailabilityReason::CapabilityUnavailable->value;
                $missing = array_filter(
                    $owners,
                    static fn (string $module): bool => array_key_exists($module, $moduleAvailable) && $moduleAvailable[$module] === false,
                );

                if ($missing !== []) {
                    $reason = UnavailabilityReason::CapabilityDisabled->value;
                }
            } elseif (! $supported) {
                $reason = UnavailabilityReason::OperationUnsupported->value;
            } elseif (in_array($capability->id, $deniedIds, true)) {
                $reason = UnavailabilityReason::AccessDenied->value;
            }

            $resolved[] = new EffectiveCapability(id: $capability->id, enabled: $enabled, reason: $reason, limits: $capability->limits);
        }

        return $resolved;
    }

    /**
     * @param  list<Operation>  $operations
     * @return list<CapabilityDescriptor>
     */
    private function capabilities(array $operations, ApiOptions $options): array
    {
        /** @var array<string, list<string>> $owners */
        $owners = [];

        foreach ($operations as $operation) {
            foreach ($operation->capabilities as $id) {
                $owners[$id][] = $operation->version.':'.$operation->id;
            }
        }

        foreach (array_keys($options->capabilities) as $id) {
            if (! isset($owners[$id])) {
                throw new InvalidArgumentException('capability: '.$id.' is not declared by an operation');
            }
        }

        ksort($owners);
        $descriptors = [];

        foreach ($owners as $id => $operationIds) {
            $meta = $options->capabilities[$id] ?? ['status' => 'available', 'limits' => []];
            sort($operationIds);
            $descriptors[] = new CapabilityDescriptor(id: $id, status: $meta['status'], operationIds: $operationIds, limits: $meta['limits']);
        }

        return $descriptors;
    }

    /**
     * @param  list<Operation>  $operations
     * @return list<DeprecationDescriptor>
     */
    private function deprecations(array $operations): array
    {
        $descriptors = [];

        foreach ($operations as $operation) {
            if ($operation->deprecation === null) {
                continue;
            }

            $row = $operation->deprecation;
            $descriptors[] = new DeprecationDescriptor(
                id: is_string($row['id'] ?? null) ? $row['id'] : '',
                deprecatedAt: is_string($row['deprecatedAt'] ?? null) ? $row['deprecatedAt'] : '',
                sunsetAt: is_string($row['sunsetAt'] ?? null) ? $row['sunsetAt'] : null,
                successor: is_string($row['successor'] ?? null) ? $row['successor'] : null,
                migrationUri: is_string($row['migrationUri'] ?? null) ? $row['migrationUri'] : '',
            );
        }

        usort($descriptors, static fn (DeprecationDescriptor $left, DeprecationDescriptor $right): int => $left->id <=> $right->id);

        return $descriptors;
    }

    /** @return list<string> */
    private function owners(ApiProfile $profile, CapabilityDescriptor $capability): array
    {
        $modules = [];

        foreach ($profile->operations as $operation) {
            if (in_array($operation->version.':'.$operation->id, $capability->operationIds, true)) {
                $modules[] = $operation->module;
            }
        }

        return array_values(array_unique($modules));
    }

    private function supported(ApiProfile $profile, CapabilityDescriptor $capability): bool
    {
        return array_any($profile->operations, fn ($operation) => in_array($operation->version.':'.$operation->id, $capability->operationIds, true) && $operation->executionSupported);
    }
}
