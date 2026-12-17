<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

use FlexCMS\Sites\{Node, SiteScope, Viewer};

/** Sites owns the durable identity used by record policy and media grants. */
interface PageConsumers
{
    /** Called inside the caller's admitted write transaction. */
    public function register(SiteScope $scope, Viewer $viewer, string $nodeId, string $title): string;

    /** Legacy slug lookup applies only to W1 identities, never Content's page-* IDs. */
    public function resolve(SiteScope $scope, string $nodeId, ?string $legacySlug = null): ?Node;
}
