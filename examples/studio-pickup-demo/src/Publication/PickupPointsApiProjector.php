<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Publication;

use FlexCMS\Publication\Contracts\BlockApiProjector;
use FlexCMS\Publication\Exceptions\PublicationException;

final class PickupPointsApiProjector implements BlockApiProjector
{
    public const string BLOCK_TYPE = 'studio.pickup-points';

    /** @var list<string> */
    private const array POINT_ALLOWED_FIELDS = ['id', 'title', 'address', 'district'];

    public function supportsBlock(string $blockType): bool
    {
        return $blockType === self::BLOCK_TYPE;
    }

    public function supportsEntityRef(string $ref): bool
    {
        return str_starts_with($ref, 'point:');
    }

    public function projectBlock(array $rawBlock, string $fallbackHref, array &$usedRefs): array
    {
        $rawData = is_array($rawBlock['data'] ?? null) ? $rawBlock['data'] : [];
        $refs = [];
        foreach (($rawData['refs'] ?? []) as $ref) {
            if (is_string($ref) && preg_match('/^point:[^,\s\/]+$/', $ref) === 1) {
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
        $out = [];
        foreach (self::POINT_ALLOWED_FIELDS as $field) {
            if (isset($closedLookup[$field]) || ! array_key_exists($field, $raw) || $raw[$field] === null) {
                continue;
            }
            $val = (string) $raw[$field];
            if ($val !== '') {
                $out[$field] = $val;
            }
        }
        if (! isset($out['id'], $out['title'], $out['address']) || 'point:'.$out['id'] !== $ref) {
            throw new PublicationException('invalid_entity', 503, "Entity '{$ref}' is missing required public fields.");
        }

        return $out;
    }
}
