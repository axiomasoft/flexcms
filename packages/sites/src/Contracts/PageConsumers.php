<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

use FlexCMS\Sites\Node;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/** Sites owns the durable identity used by record policy and media grants. */
interface PageConsumers
{
    /** Called inside the caller's admitted write transaction. */
    public function register(SiteScope $scope, Viewer $viewer, string $nodeId): string;

    /** Legacy slug lookup applies only to W1 identities, never Content's page-* IDs. */
    public function resolve(SiteScope $scope, string $nodeId, ?string $legacySlug = null): ?Node;

    /** Returns the durable version of a registered consumer node (optionally shared-locked). */
    public function consumerVersion(SiteScope $scope, string $consumer, bool $lock = false): ?int;

    /** Checks whether a published title already claims the given slug in `sit_nodes`. */
    public function hasPublishedSlug(SiteScope $scope, string $slug): bool;
}
