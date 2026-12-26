<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Publication;

use FlexCMS\Publication\Contracts\BlockApiProjector;

final class OfferGridApiProjector implements BlockApiProjector
{
    public const string BLOCK_TYPE = 'store.offer-grid';

    public function supportsBlock(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function supportsEntityRef(string $ref): bool
    {
        return str_starts_with($ref, 'offer:');
    }

    public function projectBlock(array $rawBlock, string $fallbackHref, array &$usedRefs): array
    {
        $rawData = is_array($rawBlock['data'] ?? null) ? $rawBlock['data'] : [];
        $refs = [];
        foreach (($rawData['refs'] ?? []) as $ref) {
            if (is_string($ref) && preg_match('/^offer:[^,\s\/]+$/', $ref) === 1) {
                $refs[] = $ref;
                $usedRefs[$ref] = true;
            }
        }

        $variant = (string) ($rawBlock['variant'] ?? 'default');
        if ($variant === '') {
            $variant = 'default';
        }

        return [
            'instance' => (string) ($rawBlock['instance'] ?? ''),
            'type' => (string) ($rawBlock['type'] ?? self::BLOCK_TYPE),
            'schemaVersion' => max(1, (int) ($rawBlock['schemaVersion'] ?? 1)),
            'variant' => $variant,
            'status' => 'ok',
            'data' => [
                'limit' => max(1, (int) ($rawData['limit'] ?? 1)),
                'refs' => $refs,
            ],
            'fallback' => [
                'variant' => 'default',
                'href' => $fallbackHref,
            ],
        ];
    }

    public function projectEntity(string $ref, array $raw, array $closedLookup): array
    {
        return [
            'variantId' => $raw['variantId'],
            'title' => $raw['title'],
            'price' => ['minor' => $raw['price']['minor'], 'currency' => $raw['price']['currency']],
            'available' => $raw['available'],
        ];
    }
}
