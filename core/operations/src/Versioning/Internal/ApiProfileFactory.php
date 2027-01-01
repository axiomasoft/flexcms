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
        if ($profile->capabilities === [] || $knownIds === []) {
            return [];
        }

        // Index once. Each capability then visits only its declared operations.
        $operations = [];
        foreach ($profile->operations as $operation) {
            $operations[$operation->versionedId()] = $operation;
        }
        $known = $knownIds === null ? null : array_fill_keys($knownIds, true);
        $denied = array_fill_keys($deniedIds, true);
        $resolved = [];
        foreach ($profile->capabilities as $capability) {
            if ($known !== null && ! isset($known[$capability->id])) {
                continue;
            }

            $disabled = $missing = $supported = false;
            foreach ($capability->operationIds as $id) {
                $owner = $operations[$id] ?? null;
                if ($owner === null || ! isset($moduleAvailable[$owner->module])) {
                    $missing = true;

                    continue;
                }
                $disabled = $disabled || ! $moduleAvailable[$owner->module];
                $supported = $supported || $owner->executionSupported;
            }

            $reason = match (true) {
                $disabled => UnavailabilityReason::CapabilityDisabled,
                $missing => UnavailabilityReason::CapabilityUnavailable,
                ! $supported => UnavailabilityReason::OperationUnsupported,
                isset($denied[$capability->id]) => UnavailabilityReason::AccessDenied,
                default => null,
            };
            $resolved[] = new EffectiveCapability($capability->id, $reason === null, $reason?->value, $capability->limits);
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
                $owners[$id][] = $operation->versionedId();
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
}
