<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Internal;

use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use Packman\Attributes\Internal;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Extenders\Api;

/**
 * Declaration-order-invariant registry fingerprint for CoreX Operations contracts.
 */
#[Internal]
final class CanonicalRegistryFingerprint
{
    public static function of(CompiledRegistry $registry): string
    {
        if (
            $registry->api === []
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

        return hash('sha256', JsonCanonical::encode([
            'schema' => 'corex-operations-registry/1',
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
