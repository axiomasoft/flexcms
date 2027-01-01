<?php

declare(strict_types=1);

namespace Flex\Dam\Data;

/**
 * Portable DTO describing a single placement use of a DAM asset.
 */
final readonly class AssetPlacementUse
{
    public function __construct(
        public string $placementId,
        public int $fileVersion,
        public string $ownerKind,
        public string $ownerId,
        public string $slotKey,
        public string $locale,
        public bool $revoked,
        public ?string $instance = null,
    ) {}

    /**
     * @return array{placement: array{id: string, version: int}, locations: list<array{nodeId: string, locale: string, instance: string, slot: string}>, revoked: bool}
     */
    public function toLegacyArray(): array
    {
        return [
            'placement' => [
                'id' => $this->placementId,
                'version' => $this->fileVersion,
            ],
            'locations' => [[
                'nodeId' => $this->ownerId,
                'locale' => $this->locale,
                'instance' => $this->instance ?? $this->ownerKind,
                'slot' => $this->slotKey,
            ]],
            'revoked' => $this->revoked,
        ];
    }
}
