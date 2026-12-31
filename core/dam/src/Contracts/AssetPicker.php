<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Dam\Data\AssetPickerPage;
use Flex\Dam\Data\AssetPlacementUse;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Module-independent port allowing editors (content, forms, seo, third-party)
 * to browse, upload, inspect placement uses, and revoke individual uses of DAM
 * assets without depending on `packages/media`.
 */
interface AssetPicker
{
    public function page(ExecutionContext $ctx, ?string $after = null, ?string $search = null, int $limit = 30): AssetPickerPage;

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord;

    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord;

    /** @return list<AssetPlacementUse> */
    public function uses(ExecutionContext $ctx, string $fileId): array;

    public function revokeUse(ExecutionContext $ctx, string $placementId): bool;
}
