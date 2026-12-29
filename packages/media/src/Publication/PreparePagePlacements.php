<?php

declare(strict_types=1);

namespace FlexCMS\Media\Publication;

use CoreX\Context\ExecutionContext;
use CoreX\Context\ScopeDimension;
use CoreX\Media\Contracts\AssetManager;
use CoreX\Media\Data\AssetRecord;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Sites\SiteScope;
use Tenant\Enums\IsolationMode;

/**
 * Records `cms_med_placements` for image references and returns `PreparedPlacement` receipts.
 * Wired to FlexCMS\Content\Editing\PrepareImages inside the host composition root (PublicationBindings)
 * to keep the package dependency graph strictly acyclic (content -> media).
 */
final readonly class PreparePagePlacements
{
    public function __construct(
        private AssetManager $assets,
        private PlacementRepository $placements,
    ) {}

    public function prepareForFile(
        SiteScope $site,
        string $fileId,
        string $ownerKind,
        string $ownerId,
        string $slotKey,
    ): ?PreparedPlacement {
        $ctx = new ExecutionContext(
            installationId: $site->installationId,
            tenantId: $site->accountId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($site->accountId, 'site', $site->siteId),
            locale: $site->locale,
            channel: 'web',
            restoreEpoch: $site->physical->restoreEpoch,
        );

        $asset = $this->assets->find($ctx, $fileId);
        if (! $asset instanceof AssetRecord || $asset->isRevoked() || $this->assets->isRevoked($ctx, $fileId)) {
            return null;
        }

        $placementId = $this->placements->recordPlacement(
            ctx: $ctx,
            fileId: $asset->id,
            fileVersion: $asset->version,
            ownerKind: $ownerKind,
            ownerId: $ownerId,
            slotKey: $slotKey,
            visibility: $asset->visibility,
        );

        return new PreparedPlacement(
            ref: new PlacementRef($placementId, $asset->version),
            consumer: $ownerId,
            useId: $slotKey,
            profile: 'image',
            sha256: $asset->sha256,
            mimeType: $asset->mimeType,
            sizeBytes: $asset->sizeBytes,
            width: $asset->width ?? 0,
            height: $asset->height ?? 0,
        );
    }
}
