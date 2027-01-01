<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Internal;

use Flex\Foundation\Invocation\Data\OperationBinding;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Packman\Attributes\Internal;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Extenders\Api;

/**
 * Declaration-order-invariant registry fingerprint for Flex Operations contracts.
 */
#[Internal]
final class CanonicalRegistryFingerprint
{
    /** @param array<string, array<string, OperationBinding>> $bindings */
    public static function of(CompiledRegistry $registry, array $bindings): string
    {
        if (
            $bindings === []
            && $registry->api === []
            && $registry->modules === []
            && $registry->extensions === []
            && $registry->compiler === []
            && $registry->replacements === []
            && $registry->fingerprint !== ''
        ) {
            return $registry->fingerprint;
        }

        $sortedApi = $registry->api;
        usort(
            $sortedApi,
            static fn (Api $a, Api $b): int => [
                $a->version,
                $a->operationId,
                $a->method,
                $a->path,
                $a->declaringModule,
            ] <=> [
                $b->version,
                $b->operationId,
                $b->method,
                $b->path,
                $b->declaringModule,
            ],
        );

        // Canonical JSON sorts module and operation keys. The order of the
        // declarations may change without invalidating outstanding requests.
        $sdk = [];
        foreach ($bindings as $owner => $module) {
            foreach ($module as $id => $binding) {
                $sdk[$owner][$id] = $binding->toArray();
            }
        }

        return hash('sha256', JsonCanonical::encode([
            'schema' => 'flex-operations-registry/2',
            'sdk' => $sdk,
            'canonical' => CompiledRegistry::hashCanonical(
                $registry->compiler,
                $registry->modules,
                $registry->extensions,
                $registry->replacements,
            ),
            'api' => array_map(
                static fn (Api $api): array => CompiledRegistry::extenderToArray($api),
                $sortedApi,
            ),
        ]));
    }
}
