<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\AssetPage;
use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Data\AssetUpload;
use FlexCMS\Dam\Enums\AssetVisibility;
use FlexCMS\Foundation\Context\ExecutionContext;

interface AssetManager
{
    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord;

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord;

    public function findByShortId(ExecutionContext $ctx, string $shortId): ?AssetRecord;

    public function findBySlug(ExecutionContext $ctx, string $slug, ?string $ext = null): ?AssetRecord;

    public function list(ExecutionContext $ctx, ?string $folderId = null, ?string $search = null, ?string $after = null, int $limit = 50): AssetPage;

    public function move(ExecutionContext $ctx, string $fileId, ?string $folderId): AssetRecord;

    /**
     * @param  list<string>  $tagSlugs
     */
    public function tag(ExecutionContext $ctx, string $fileId, array $tagSlugs): AssetRecord;

    public function setFocalPoint(ExecutionContext $ctx, string $fileId, float $focalX, float $focalY): AssetRecord;

    public function setVisibility(ExecutionContext $ctx, string $fileId, AssetVisibility $visibility): AssetRecord;

    public function delete(ExecutionContext $ctx, string $fileId): bool;

    public function restore(ExecutionContext $ctx, string $fileId): AssetRecord;

    public function isRevoked(ExecutionContext $ctx, string $fileId): bool;

    /** @return resource */
    public function openReadStream(ExecutionContext $ctx, string $fileId): mixed;

    public function blobExists(string $blobId): bool;

    public function blobStorageKey(string $blobId): ?string;
}
