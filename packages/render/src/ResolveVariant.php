<?php

declare(strict_types=1);

namespace Flex\Render;

use DomainException;
use Flex\Render\Data\ResolvedVariant;

/**
 * Resolves the exact block view variant across site-bound layers in C5 priority order.
 */
final class ResolveVariant
{
    /**
     * @param  array<string, array<string, array<string, mixed>>>  $layers  Layers already bound to site and release.
     * @param  array<string, bool>  $allowFallback  Declared variants, indexed by name.
     */
    public function resolve(
        array $layers,
        array $allowFallback,
        int $contract,
        ?string $requested,
    ): ResolvedVariant {
        $first = $requested ?? 'default';

        if (! array_key_exists($first, $allowFallback)) {
            throw new DomainException('unknown_variant');
        }

        $names = [$first];
        if ($first !== 'default' && $allowFallback[$first]) {
            $names[] = 'default';
        }

        foreach ($names as $variant) {
            foreach (['studio', 'project', 'theme', 'parent', 'package'] as $layer) {
                if (! array_key_exists($variant, $layers[$layer] ?? [])) {
                    continue;
                }

                $candidate = $layers[$layer][$variant];
                if (($candidate['viewContract'] ?? null) !== $contract) {
                    throw new DomainException('view_contract_mismatch');
                }
                if (($candidate['assetsReady'] ?? false) !== true) {
                    throw new DomainException('assets_unavailable');
                }

                return new ResolvedVariant(
                    layer: $layer,
                    variant: $variant,
                    view: (string) $candidate['path'],
                    fallback: $first !== $variant,
                );
            }
        }

        throw new DomainException('variant_missing');
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $layers  Layers already bound to site and release.
     * @param  array<string,bool>  $allowFallback  Declared variants, indexed by name.
     * @return array{layer:string,variant:string,view:string,fallback:bool}
     */
    public function handle(
        array $layers,
        array $allowFallback,
        int $contract,
        ?string $requested,
    ): array {
        return $this->resolve($layers, $allowFallback, $contract, $requested)->toArray();
    }
}
