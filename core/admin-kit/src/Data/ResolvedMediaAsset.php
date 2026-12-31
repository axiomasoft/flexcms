<?php

declare(strict_types=1);

namespace Flex\AdminKit\Data;

use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Enums\AssetVisibility;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Typed representation of a media asset verified by MediaPickerField during dehydration.
 */
final readonly class ResolvedMediaAsset
{
    public function __construct(
        public AssetVisibility $visibility,
        public bool $authorized,
        public ?string $scopeId = null,
        public ?string $scopeType = null,
        public ?string $tenantId = null,
    ) {}

    public static function fromAssetRecord(
        AssetRecord $record,
        ExecutionContext $ctx,
        bool $authorized = true,
    ): self {
        return new self(
            visibility: $record->visibility,
            authorized: $authorized,
            scopeId: $record->scopeId,
            scopeType: $record->scopeType,
            tenantId: $ctx->tenantId,
        );
    }

    /**
     * @param  array{siteId?: string, scopeId?: string, scopeType?: string, tenantId?: string, visibility: string|AssetVisibility, authorized: bool}  $data
     */
    public static function fromArray(array $data): self
    {
        $visibility = $data['visibility'] instanceof AssetVisibility
            ? $data['visibility']
            : AssetVisibility::from($data['visibility']);

        return new self(
            visibility: $visibility,
            authorized: $data['authorized'],
            scopeId: $data['scopeId'] ?? $data['siteId'] ?? null,
            scopeType: $data['scopeType'] ?? null,
            tenantId: $data['tenantId'] ?? null,
        );
    }
}
