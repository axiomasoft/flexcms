<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Clean, typed facade for managing site media sources, grants, and revocations.
 */
final readonly class MediaManager
{
    public function __construct(
        private SourceLibrary $library,
        private StoreSource $storeSource,
        private RevokeGrant $revokeGrant,
    ) {}

    /** @return array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string} */
    public function listSources(SiteScope $scope, Viewer $viewer, ?string $after = null): array
    {
        return $this->library->page($scope, $viewer, $after);
    }

    public function findSource(SiteScope $scope, Viewer $viewer, string $fileId): SourceRef
    {
        return $this->library->source($scope, $viewer, $fileId);
    }

    public function upload(SiteScope $scope, Viewer $viewer, SourceUpload $upload): SourceRef
    {
        return $this->storeSource->handle($scope, $viewer, $upload);
    }

    public function revoke(
        SiteScope $scope,
        Viewer $viewer,
        GrantRef $grant,
        string $changeId,
        bool $sourceWide = false,
    ): int {
        return $this->revokeGrant->handle($scope, $viewer, $grant, $changeId, $sourceWide);
    }
}
