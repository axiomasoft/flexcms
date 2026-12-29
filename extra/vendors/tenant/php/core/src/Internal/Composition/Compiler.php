<?php

declare(strict_types=1);

namespace Tenant\Internal\Composition;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Composition\CompiledComposition;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ProfileRef;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Validation\Validate;

#[Internal]
final class Compiler
{
    /**
     * @param  list<ParticipantDeclaration>  $declarations
     * @param  array<string, mixed>  $profiles
     * @param  array<mixed>  $services
     */
    public function compile(array $declarations, array $profiles, array $services): CompiledComposition
    {
        self::validateProfiles($profiles);
        ['ids' => $serviceIds, 'slots' => $serviceSlots, 'capabilities' => $serviceCapabilities] = self::compileServices($services);
        $indexed = self::indexDeclarations($declarations, $serviceIds);
        ['active' => $active, 'replaced' => $replaced] = self::applyReplacements($indexed);
        $edges = self::buildGraph($active, $replaced, $profiles, $serviceSlots, $serviceCapabilities);
        $order = self::topologicalSort($active, $edges);

        return new CompiledComposition(
            1,
            $order,
            $profiles,
            array_map(static fn (string $id): ParticipantDeclaration => $active[$id], $order),
            $serviceSlots,
        );
    }

    /**
     * @param  array<mixed>  $services
     * @return array{ids: array<string, true>, slots: array<string, object>, capabilities: array<string, int>}
     */
    private static function compileServices(array $services): array
    {
        $serviceSlots = [];
        $serviceIds = [];
        $serviceCapabilities = [];

        foreach ($services as $service) {
            if (! is_array($service)) {
                throw new TenantFailure('unsupported_capability');
            }
            $id = $service['id'] ?? null;
            if (! is_string($id) || ! Validate::isQualifiedId($id) || isset($serviceIds[$id])) {
                throw new TenantFailure('duplicate_implementation');
            }
            $slot = $service['slot'] ?? null;
            if (! is_string($slot)) {
                throw new TenantFailure('unsupported_capability');
            }
            if (isset($serviceSlots[$slot])) {
                throw new TenantFailure('exclusive_slot_conflict');
            }
            if (($service['spiVersion'] ?? null) !== 1) {
                throw new TenantFailure('incompatible_spi');
            }
            $type = ServiceSlots::expectedInterface($slot) ?? throw new TenantFailure('unsupported_capability');
            $instance = $service['service'] ?? null;
            if (! is_object($instance) || ! $instance instanceof $type) {
                throw new TenantFailure('replacement_incompatible');
            }
            $capabilities = $service['capabilities'] ?? null;
            if (! is_array($capabilities) || ! array_is_list($capabilities)) {
                throw new TenantFailure('unsupported_capability');
            }

            $serviceIds[$id] = true;
            $serviceSlots[$slot] = $instance;
            $provided = [];
            foreach ($capabilities as $capability) {
                if (! is_string($capability)) {
                    throw new TenantFailure('unsupported_capability');
                }
                try {
                    new CapabilityId($capability);
                } catch (InvalidArgumentException $failure) {
                    throw new TenantFailure('unsupported_capability', [$failure]);
                }
                if (isset($provided[$capability])) {
                    continue;
                }
                $provided[$capability] = true;
                $serviceCapabilities[$capability] = ($serviceCapabilities[$capability] ?? 0) + 1;
            }
        }

        return [
            'ids' => $serviceIds,
            'slots' => $serviceSlots,
            'capabilities' => $serviceCapabilities,
        ];
    }

    /**
     * @param  list<ParticipantDeclaration>  $declarations
     * @param  array<string, true>  $serviceIds
     * @return array<string, ParticipantDeclaration>
     */
    private static function indexDeclarations(array $declarations, array $serviceIds): array
    {
        $all = [];
        foreach ($declarations as $declaration) {
            if (isset($all[$declaration->id]) || isset($serviceIds[$declaration->id])) {
                throw new TenantFailure('duplicate_implementation');
            }
            if (! Validate::isQualifiedId($declaration->id)) {
                throw new TenantFailure('missing_dependency');
            }
            if ($declaration->spiVersion !== 1) {
                throw new TenantFailure('incompatible_spi');
            }
            $all[$declaration->id] = $declaration;
        }

        return $all;
    }

    /**
     * @param  array<string, ParticipantDeclaration>  $all
     * @return array{active: array<string, ParticipantDeclaration>, replaced: array<string, string>}
     */
    private static function applyReplacements(array $all): array
    {
        $replaced = [];
        foreach ($all as $declaration) {
            if ($declaration->replaces === null) {
                continue;
            }
            $old = $all[$declaration->replaces] ?? throw new TenantFailure('replacement_target_missing');
            if (isset($replaced[$old->id])) {
                throw new TenantFailure('replacement_conflict');
            }
            $oldProvides = array_map(static fn (CapabilityId $capability): string => $capability->id, $old->provides);
            $newProvides = array_map(static fn (CapabilityId $capability): string => $capability->id, $declaration->provides);
            if (
                $old->replaces !== null
                || $declaration->id === $old->id
                || $declaration->stage !== $old->stage
                || array_diff($declaration->exclusiveSlots, $old->exclusiveSlots) !== []
                || array_diff($old->exclusiveSlots, $declaration->exclusiveSlots) !== []
                || array_diff($oldProvides, $newProvides) !== []
            ) {
                throw new TenantFailure('replacement_incompatible');
            }
            $replaced[$old->id] = $declaration->id;
        }
        foreach ($replaced as $old => $new) {
            if (isset($replaced[$new])) {
                throw new TenantFailure('replacement_conflict');
            }
            unset($all[$old]);
        }

        return ['active' => $all, 'replaced' => $replaced];
    }

    /**
     * @param  array<string, ParticipantDeclaration>  $active
     * @param  array<string, string>  $replaced
     * @param  array<string, mixed>  $profiles
     * @param  array<string, object>  $serviceSlots
     * @param  array<string, int>  $serviceCapabilities
     * @return array<string, array<string, bool>>
     */
    private static function buildGraph(
        array $active,
        array $replaced,
        array $profiles,
        array $serviceSlots,
        array $serviceCapabilities,
    ): array {
        $slots = [];
        $providers = [];
        $edges = [];

        foreach ($active as $id => $declaration) {
            $edges[$id] = [];
            foreach ($declaration->exclusiveSlots as $slot) {
                if (! Validate::isQualifiedId($slot)) {
                    throw new TenantFailure('exclusive_slot_conflict');
                }
                if (isset($slots[$slot]) || isset($serviceSlots[$slot])) {
                    throw new TenantFailure('exclusive_slot_conflict');
                }
                $slots[$slot] = $id;
            }
            $provided = [];
            foreach ($declaration->provides as $capability) {
                if (isset($provided[$capability->id])) {
                    continue;
                }
                $provided[$capability->id] = true;
                $providers[$capability->id][] = $id;
            }
        }

        self::validateProfileCapabilities($profiles, $providers, $serviceCapabilities, $serviceSlots);

        foreach ($active as $id => $declaration) {
            foreach ($declaration->requires as $capability) {
                $owners = $providers[$capability->id] ?? [];
                for ($i = 0; $i < ($serviceCapabilities[$capability->id] ?? 0); $i++) {
                    $owners[] = null;
                }
                if ($owners === []) {
                    throw new TenantFailure('unsupported_capability');
                }
                if (count($owners) > 1) {
                    throw new TenantFailure('ambiguous_capability');
                }
                if ($owners[0] !== null && $owners[0] !== $id) {
                    self::addEdge($edges, $active, $owners[0], $id);
                }
            }
            foreach ($declaration->before as $target) {
                self::addEdge($edges, $active, $id, $replaced[$target] ?? $target);
            }
            foreach ($declaration->after as $target) {
                self::addEdge($edges, $active, $replaced[$target] ?? $target, $id);
            }
        }

        return $edges;
    }

    /**
     * @param  array<string, ParticipantDeclaration>  $active
     * @param  array<string, array<string, bool>>  $edges
     * @return list<string>
     */
    private static function topologicalSort(array $active, array $edges): array
    {
        $indegree = [];
        $resourceCount = 0;
        foreach ($active as $id => $declaration) {
            $indegree[$id] = 0;
            if ($declaration->stage === ParticipantStage::Resource) {
                $resourceCount++;
            }
        }
        foreach ($edges as $out) {
            foreach ($out as $target => $_) {
                $indegree[$target]++;
            }
        }

        $readyResource = [];
        $readyProduct = [];
        foreach ($active as $id => $declaration) {
            if ($indegree[$id] !== 0) {
                continue;
            }
            if ($declaration->stage === ParticipantStage::Resource) {
                self::heapPush($readyResource, $id);
            } else {
                self::heapPush($readyProduct, $id);
            }
        }

        $order = [];
        for ($i = 0; $i < $resourceCount; $i++) {
            if ($readyResource === []) {
                throw new TenantFailure('dependency_cycle');
            }
            $id = self::heapPop($readyResource);
            $order[] = $id;
            foreach ($edges[$id] as $target => $_) {
                $indegree[$target]--;
                if ($indegree[$target] === 0) {
                    if ($active[$target]->stage === ParticipantStage::Resource) {
                        self::heapPush($readyResource, $target);
                    } else {
                        self::heapPush($readyProduct, $target);
                    }
                }
            }
        }

        $productCount = count($active) - $resourceCount;
        for ($i = 0; $i < $productCount; $i++) {
            if ($readyProduct === []) {
                throw new TenantFailure('dependency_cycle');
            }
            $id = self::heapPop($readyProduct);
            $order[] = $id;
            foreach ($edges[$id] as $target => $_) {
                $indegree[$target]--;
                if ($indegree[$target] === 0) {
                    self::heapPush($readyProduct, $target);
                }
            }
        }

        return $order;
    }

    /**
     * @param  array<int, string>  $heap
     *
     * @param-out array<int, string> $heap
     */
    private static function heapPush(array &$heap, string $value): void
    {
        $index = count($heap);
        $heap[$index] = $value;
        while ($index > 0) {
            $parent = intdiv($index - 1, 2);
            if (strcmp($heap[$parent], $value) <= 0) {
                break;
            }
            $heap[$index] = $heap[$parent];
            $heap[$parent] = $value;
            $index = $parent;
        }
    }

    /**
     * @param  non-empty-array<int, string>  $heap
     *
     * @param-out array<int, string> $heap
     */
    private static function heapPop(array &$heap): string
    {
        $min = $heap[0];
        $last = array_pop($heap);
        $count = count($heap);
        if ($count === 0) {
            return $min;
        }
        $heap[0] = $last;
        $index = 0;
        while (true) {
            $left = ($index * 2) + 1;
            if ($left >= $count) {
                break;
            }
            $smallest = $left;
            $right = $left + 1;
            if ($right < $count && strcmp($heap[$right], $heap[$left]) < 0) {
                $smallest = $right;
            }
            if (strcmp($last, $heap[$smallest]) <= 0) {
                break;
            }
            $heap[$index] = $heap[$smallest];
            $heap[$smallest] = $last;
            $index = $smallest;
        }

        return $min;
    }

    /**
     * @param  array<string, mixed>  $profiles
     * @param  array<string, list<string>>  $providers  Effective participants, after replacements.
     * @param  array<string, int>  $serviceCapabilities  Selected typed host services.
     * @param  array<string, object>  $serviceSlots  Selected service slots.
     */
    private static function validateProfileCapabilities(
        array $profiles,
        array $providers,
        array $serviceCapabilities,
        array $serviceSlots,
    ): void {
        foreach ($profiles as $profile) {
            if (! is_array($profile)) {
                continue;
            }
            if (array_key_exists('bindingCapability', $profile) && $profile['bindingCapability'] !== null) {
                if (! ($serviceSlots[ServiceSlots::BINDING_DEFAULT] ?? null) instanceof BindingVerifier) {
                    throw new TenantFailure('unsupported_capability');
                }
            }
            if (! array_key_exists('requiredCapabilities', $profile)) {
                continue;
            }
            $required = $profile['requiredCapabilities'];
            if (! is_array($required) || ! array_is_list($required)) {
                throw new TenantFailure('unsupported_capability');
            }
            foreach ($required as $capability) {
                if (! is_string($capability)) {
                    throw new TenantFailure('unsupported_capability');
                }
                try {
                    new CapabilityId($capability);
                } catch (InvalidArgumentException $failure) {
                    throw new TenantFailure('unsupported_capability', [$failure]);
                }
                $count = count($providers[$capability] ?? []) + ($serviceCapabilities[$capability] ?? 0);
                if ($count === 0) {
                    throw new TenantFailure('unsupported_capability');
                }
                if ($count > 1) {
                    throw new TenantFailure('ambiguous_capability');
                }
            }
        }
    }

    /** @param array<mixed> $profiles */
    private static function validateProfiles(array $profiles): void
    {
        self::assertScalarOrNullTree($profiles);

        foreach ($profiles as $profileId => $profile) {
            if (! is_string($profileId) || ! is_array($profile)) {
                throw new UnsupportedProfile;
            }
            $version = $profile['version'] ?? null;
            if (! is_int($version)) {
                throw new UnsupportedProfile;
            }
            try {
                new ProfileRef($profileId, $version);
            } catch (InvalidArgumentException $failure) {
                throw new UnsupportedProfile([$failure]);
            }

            $modes = $profile['modes'] ?? null;
            if (! is_array($modes) || $modes === [] || ! array_is_list($modes)) {
                throw new UnsupportedProfile;
            }
            foreach ($modes as $mode) {
                if (! is_string($mode) || IsolationMode::tryFrom($mode) === null) {
                    throw new UnsupportedProfile;
                }
            }

            if (array_key_exists('bindingCapability', $profile) && $profile['bindingCapability'] !== null) {
                $bindingCapability = $profile['bindingCapability'];
                if (! is_string($bindingCapability) || ! Validate::isQualifiedId($bindingCapability)) {
                    throw new TenantFailure('unsupported_capability');
                }
            }
        }
    }

    /** @param array<mixed> $values */
    private static function assertScalarOrNullTree(array $values): void
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                self::assertScalarOrNullTree($value);

                continue;
            }
            if (! is_scalar($value) && $value !== null) {
                throw new TenantFailure('unsupported_capability');
            }
        }
    }

    /**
     * @param  array<string, array<string, bool>>  $edges
     * @param  array<string, ParticipantDeclaration>  $all
     */
    private static function addEdge(array &$edges, array $all, string $from, string $to): void
    {
        if (! isset($all[$from], $all[$to])) {
            throw new TenantFailure('missing_dependency');
        }
        if ($all[$from]->stage === ParticipantStage::Product && $all[$to]->stage === ParticipantStage::Resource) {
            throw new TenantFailure('invalid_stage_order');
        }
        $edges[$from][$to] = true;
    }
}
